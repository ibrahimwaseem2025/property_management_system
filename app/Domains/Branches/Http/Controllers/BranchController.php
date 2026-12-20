<?php

declare(strict_types=1);

namespace App\Domains\Branches\Http\Controllers;

use App\Domains\Branches\Models\Branch;
use App\Domains\Modules\Services\ModuleRegistry;
use App\Domains\Operations\Models\Activity;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CRUD + staff/manager management for the Branch module — the Phase 1
 * organisational foundation. A lean module like EquipmentCategory: no file
 * area, an activity Log, workspace scoping via the BelongsToWorkspace trait.
 *
 * Access model:
 *  - View (index / show / live-row): any workspace member — `ResolveWorkspace`
 *    has already 403'd non-members, so no extra check here.
 *  - Manage (create / edit / archive / activate / delete / staff / manager):
 *    the `manage branches` permission (workspace Admin + Editor) via
 *    Workspace::canManageBranches; super-admins pass through Gate::before.
 *
 * Branch ids from another workspace 404 (assertBelongs) — the global scope
 * plus this guard makes cross-workspace operations unreachable.
 */
class BranchController extends Controller
{
    use BroadcastsResourceChanges;

    /** Page size for the index datatable. */
    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);

        $sortMap = ['name' => 'name', 'staff_count' => 'users_count', 'created_at' => 'created_at'];
        $sort = $sortMap[$request->string('sort')->toString()] ?? 'name';
        $dir = $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc';

        $query = $this->baseQuery($request, $workspace)
            ->withCount('users')
            ->with('manager:id,first_name,last_name,email')
            ->orderBy($sort, $dir);
        if ($sort !== 'name') {
            $query->orderBy('name'); // stable secondary order
        }

        $status = $request->string('status')->toString();
        if ($status === 'active' || $status === 'archived') {
            $query->where('is_active', $status === 'active');
        }

        $branches = $query->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Branch $branch): array => $this->row($branch));

        return Inertia::render('Branches/Index', [
            'branches' => $branches,
            'can_manage' => $workspace->canManageBranches($request->user(), $workspace),
            'search' => $request->string('q')->toString() ?: null,
            'status' => in_array($status, ['active', 'archived'], true) ? $status : null,
            'stats' => $this->workspaceStats($workspace),
        ]);
    }

    /**
     * One row in the exact index list-shape, for surgical live updates — the
     * client fetches just the changed branch instead of reloading the page.
     */
    public function liveRow(Request $request, Branch $branch): JsonResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);

        $branch->loadCount('users')->load('manager:id,first_name,last_name,email');

        return response()->json($this->row($branch));
    }

    public function store(Request $request): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $data = $this->validateBranch($request, $workspace);
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        $branch = Branch::create([
            ...$data,
            'workspace_id' => $workspace->id,
            'slug' => $this->uniqueSlug($workspace, $data['name']),
        ]);

        $this->broadcastResourceChanged('branches', 'created', $branch->id, $workspace->id);

        return redirect()
            ->route('workspace.branches.show', ['workspace' => $workspace->slug, 'branch' => $branch->id])
            ->with('success', __('branch.created', ['name' => $branch->name]));
    }

    public function show(Request $request, Branch $branch): Response
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);

        $branch->load('manager:id,first_name,last_name,email');

        // Assigned staff, in the exact shape the staff table renders. No
        // custom column select here so the pivot timestamps hydrate too.
        $staff = $branch->users()
            ->orderBy('users.first_name')
            ->orderBy('users.last_name')
            ->get()
            ->map(function (User $u): array {
                /** @var Carbon|null $assignedAt */
                $assignedAt = data_get($u, 'pivot.created_at');

                return [
                    'id' => $u->id,
                    'name' => $u->fullName(),
                    'email' => $u->email,
                    'assigned_at' => $assignedAt?->toIso8601String(),
                ];
            })
            ->all();

        // Workspace members NOT yet assigned to this branch — the picker's
        // options. Members only: a branch can never hold a non-member.
        $availableUsers = $workspace->users()
            ->whereNotIn('users.id', $branch->users()->allRelatedIds())
            ->orderBy('users.first_name')
            ->orderBy('users.last_name')
            ->get(['users.id', 'users.first_name', 'users.last_name', 'users.email'])
            ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->fullName(), 'email' => $u->email])
            ->all();

        return Inertia::render('Branches/Show', [
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'slug' => $branch->slug,
                'address' => $branch->address,
                'is_active' => (bool) $branch->is_active,
                'created_at' => $branch->created_at?->toIso8601String(),
                'manager' => $branch->manager !== null ? [
                    'id' => $branch->manager->id,
                    'name' => $branch->manager->fullName(),
                    'email' => $branch->manager->email,
                ] : null,
            ],
            'staff' => $staff,
            'available_users' => $availableUsers,
            // The Log is composable — skip the query when the feature is off.
            'activities' => app(ModuleRegistry::class)->featureEnabled('branch', 'log', $workspace)
                ? $this->activities($branch)
                : [],
            'can_manage' => $workspace->canManageBranches($request->user(), $workspace),
        ]);
    }

    public function update(Request $request, Branch $branch): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $data = $this->validateBranch($request, $workspace, $branch);

        // The slug is immutable after creation (rename keeps it), and
        // `is_active` only changes when the payload explicitly carries it —
        // validate() drops absent keys under the `sometimes` rule, so update()
        // naturally leaves untouched fields alone. Archive/activate have their
        // own dedicated endpoints.
        $branch->update($data);

        $this->broadcastResourceChanged('branches', 'updated', $branch->id, $workspace->id);

        return back()->with('success', __('branch.updated'));
    }

    public function archive(Request $request, Branch $branch): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $branch->update(['is_active' => false]);

        $this->broadcastResourceChanged('branches', 'updated', $branch->id, $workspace->id);

        return back()->with('success', __('branch.archived', ['name' => $branch->name]));
    }

    public function activate(Request $request, Branch $branch): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $branch->update(['is_active' => true]);

        $this->broadcastResourceChanged('branches', 'updated', $branch->id, $workspace->id);

        return back()->with('success', __('branch.activated'));
    }

    public function destroy(Request $request, Branch $branch): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $branch->delete(); // pivot rows cascade (branch_user FK)

        $this->broadcastResourceChanged('branches', 'deleted', $branch->id, $workspace->id);

        return redirect()
            ->route('workspace.branches.index', ['workspace' => $workspace->slug])
            ->with('success', __('branch.deleted'));
    }

    // ── Staff assignment ─────────────────────────────────────────────────────

    public function assignStaff(Request $request, Branch $branch): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $data = $request->validate(
            [
                'user_id' => [
                    'required', 'integer',
                    // Must already be a member of this branch's workspace…
                    Rule::exists('workspace_user', 'user_id')->where('workspace_id', $workspace->id),
                    // …and not assigned to this branch yet.
                    Rule::unique('branch_user', 'user_id')->where('branch_id', $branch->id),
                ],
            ],
            ['user_id.unique' => __('branch.already_assigned')],
        );

        $branch->users()->attach((int) $data['user_id']);

        // H2.1: the branch grant is an authorization change — it is audited
        // (who granted which staff onto which branch, in which workspace).
        activity()
            ->performedOn($branch)
            ->causedBy($request->user())
            ->withProperties([
                'workspace_id' => $workspace->id,
                'staff_user_id' => (int) $data['user_id'],
            ])
            ->log('branch.staff.assigned');

        $this->broadcastResourceChanged('branches', 'updated', $branch->id, $workspace->id);

        return back()->with('success', __('branch.staff_assigned', ['name' => $branch->name]));
    }

    public function removeStaff(Request $request, Branch $branch, User $user): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);
        abort_unless($branch->users()->whereKey($user->getKey())->exists(), 404);

        // Manager stays reachable: they must be reassigned first so a branch
        // never silently loses its point of contact.
        if ($branch->manager_id === $user->getKey()) {
            return back()->with('error', __('branch.manager_remove_first'));
        }

        $branch->users()->detach($user->getKey());

        activity()
            ->performedOn($branch)
            ->causedBy($request->user())
            ->withProperties([
                'workspace_id' => $branch->workspace_id,
                'staff_user_id' => (int) $user->getKey(),
            ])
            ->log('branch.staff.revoked');

        $this->broadcastResourceChanged('branches', 'updated', $branch->id, $workspace->id);

        return back()->with('success', __('branch.staff_removed', ['name' => $branch->name]));
    }

    public function setManager(Request $request, Branch $branch): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertBelongs($branch, $workspace);
        abort_unless($workspace->canManageBranches($request->user(), $workspace), 403);

        $data = $request->validate([
            // Nullable — sending null clears the manager. The target must be a
            // member of this workspace (the pivot invariant follows below).
            'manager_id' => ['nullable', 'integer', Rule::exists('workspace_user', 'user_id')->where('workspace_id', $workspace->id)],
        ]);

        $managerId = $data['manager_id'] !== null ? (int) $data['manager_id'] : null;

        // Invariant: the manager is always an assigned staff member — attach
        // first when they aren't on the branch yet.
        if ($managerId !== null && ! $branch->users()->whereKey($managerId)->exists()) {
            $branch->users()->attach($managerId);
        }

        $branch->update(['manager_id' => $managerId]);

        $this->broadcastResourceChanged('branches', 'updated', $branch->id, $workspace->id);

        return back()->with('success', $managerId !== null ? __('branch.manager_set') : __('branch.manager_cleared'));
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Shared base query for index(): workspace-scoped with the search filter
     * so the toolbar state round-trips through the URL.
     *
     * @return Builder<Branch>
     */
    private function baseQuery(Request $request, Workspace $workspace): Builder
    {
        $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        return Branch::query()
            ->where('workspace_id', $workspace->id)
            ->when($request->string('q')->toString(), function (Builder $query, string $search) use ($op): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(function (Builder $q) use ($like, $op): void {
                    $q->where('name', $op, $like)
                        ->orWhere('slug', $op, $like)
                        ->orWhere('address', $op, $like);
                });
            });
    }

    /**
     * One index row / live-row payload in the shape the datatable renders.
     *
     * @return array<string, mixed>
     */
    private function row(Branch $branch): array
    {
        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'slug' => $branch->slug,
            'address' => $branch->address,
            'is_active' => (bool) $branch->is_active,
            'manager' => $branch->manager !== null ? [
                'id' => $branch->manager->id,
                'name' => $branch->manager->fullName(),
            ] : null,
            'staff_count' => $branch->users_count ?? $branch->users()->count(),
            'created_at' => $branch->created_at?->toIso8601String(),
        ];
    }

    /**
     * Lightweight workspace statistics for the index header strip.
     *
     * @return array{total: int, active: int, archived: int, staff_assigned: int}
     */
    private function workspaceStats(Workspace $workspace): array
    {
        $base = Branch::query()->where('workspace_id', $workspace->id);

        return [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('is_active', true)->count(),
            'archived' => (clone $base)->where('is_active', false)->count(),
            // Distinct staff across all of the workspace's branches (a person
            // assigned to two branches counts once).
            'staff_assigned' => DB::table('branch_user')
                ->whereIn('branch_id', (clone $base)->select('id'))
                ->distinct()
                ->count('user_id'),
        ];
    }

    /**
     * The branch's audit trail for the Show-page Log timeline.
     *
     * @return array<int, array<string, mixed>>
     */
    private function activities(Branch $branch): array
    {
        return Activity::query()
            ->where('log_name', 'branch')
            ->where('subject_type', $branch->getMorphClass())
            ->where('subject_id', $branch->id)
            ->with('causer:id,email,first_name,last_name')
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (Activity $a): array => [
                'id' => $a->id,
                'event' => $a->event,
                'description' => $a->description,
                'created_at' => $a->created_at?->toIso8601String(),
                'causer' => $a->causer ? [
                    'id' => $a->causer->getKey(),
                    'name' => trim(($a->causer->first_name ?? '').' '.($a->causer->last_name ?? '')) ?: ($a->causer->email ?? null),
                ] : null,
            ])
            ->all();
    }

    /**
     * Branch payload validation. `is_active` is `sometimes`: store defaults it
     * to true; update only touches it when the payload carries it.
     *
     * @return array{name: string, address: string|null, is_active?: bool}
     */
    private function validateBranch(Request $request, Workspace $workspace, ?Branch $branch = null): array
    {
        /** @var array{name: string, address: string|null, is_active?: bool} $data */
        $data = $request->validate([
            // Branch names are unique inside their workspace (two "Malé
            // Branch" rows would make every later "branch of unit X" lookup
            // ambiguous). The unique(...) check is scoped per workspace —
            // another workspace's branch never blocks this one.
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('branches', 'name')
                    ->where('workspace_id', $workspace->id)
                    ->ignore($branch?->getKey()),
            ],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return $data;
    }

    /**
     * Generate a per-workspace-unique slug from the branch name — "Malé
     * Branch" → "male-branch", collisions get -2, -3, … The DB unique index
     * is the race-condition backstop; this loop is the friendly path.
     */
    private function uniqueSlug(Workspace $workspace, string $name): string
    {
        $base = Str::slug($name) ?: 'branch';
        $slug = $base;
        $attempt = 2;

        while (Branch::query()
            ->withoutGlobalScope('workspace')
            ->where('workspace_id', $workspace->id)
            ->where('slug', $slug)
            ->exists()) {
            $slug = $base.'-'.$attempt++;
        }

        return $slug;
    }

    private function assertBelongs(Branch $branch, Workspace $workspace): void
    {
        abort_unless($branch->workspace_id === $workspace->id, 404);
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');
        if ($workspace instanceof Workspace) {
            return $workspace;
        }

        $slug = config('workspaces.default_workspace_slug');
        $fallback = $slug ? Workspace::query()->where('slug', $slug)->first() : null;
        abort_if($fallback === null, 404);

        return $fallback;
    }
}
