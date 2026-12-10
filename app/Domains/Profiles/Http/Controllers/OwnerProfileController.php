<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Http\Controllers;

use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Unique;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner Profile management (Phase 2) — the Property Owner identity records.
 *
 * Access model:
 *  - List / view basic data: `view owner profiles` — or the owner themself
 *    (their own profile page).
 *  - Manage (create for an Owner-role member, edit): `manage owner profiles`
 *    — or the owner themself.
 *  - Sensitive data (ID document + payout details): `view owner sensitive
 *    data` — or the owner themself. Rendered as a dedicated `sensitive`
 *    payload that is simply ABSENT for everyone else, so unpermitted fields
 *    never leave the backend at all (not even masked).
 *
 * Profiles are not workspace-scoped rows (they belong to the global user);
 * every route asserts the profile's user is a member of the active workspace
 * (404 otherwise) — the same cross-workspace guard style as the Branch
 * module's assertBelongs.
 */
class OwnerProfileController extends Controller
{
    /** Page size for the index list. */
    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('view owner profiles'), 403);

        $teamKey = config('permission.column_names.team_foreign_key');
        $mhrTable = config('permission.table_names.model_has_roles');

        // Workspace members holding the Owner role ON THIS WORKSPACE, each
        // with (or without) their profile. Profile status matters: an
        // Owner-role member without a profile is exactly what the "create
        // profile" dialog consumes.
        $query = $workspace->users()
            ->whereHas('roles', function (Builder $q) use ($mhrTable, $teamKey, $workspace): void {
                $q->where('roles.name', 'Owner')
                    ->where("{$mhrTable}.{$teamKey}", $workspace->id);
            })
            ->with('ownerProfile:id,user_id,phone,island,created_at')
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('users.first_name', $op, $like)
                        ->orWhere('users.last_name', $op, $like)
                        ->orWhere('users.email', $op, $like);
                });
            })
            ->orderBy('users.first_name')
            ->orderBy('users.last_name');

        $owners = $query->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (User $user): array => $this->row($user));

        return Inertia::render('Profiles/Owners/Index', [
            'owners' => $owners,
            'can_manage' => $request->user()->can('manage owner profiles'),
            'search' => $request->string('q')->toString() ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage owner profiles'), 403);

        $teamKey = config('permission.column_names.team_foreign_key');
        $mhrTable = config('permission.table_names.model_has_roles');

        $data = $request->validate([
            // The target must be a member of THIS workspace holding the Owner
            // role — a profile never attaches to a foreign user or to a
            // member who isn't actually an owner of this workspace.
            'user_id' => [
                'required', 'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($workspace, $mhrTable, $teamKey): void {
                    $member = $workspace->users()
                        ->whereHas('roles', function (Builder $q) use ($mhrTable, $teamKey, $workspace): void {
                            $q->where('roles.name', 'Owner')
                                ->where("{$mhrTable}.{$teamKey}", $workspace->id);
                        })
                        ->whereKey((int) $value)
                        ->exists();
                    if (! $member) {
                        $fail(__('profiles.owner.store_requires_owner_role'));
                    }
                },
                Rule::unique('owner_profiles', 'user_id'),
            ],
            ...$this->fieldRules(null),
        ]);

        $profile = OwnerProfile::create([
            'user_id' => (int) $data['user_id'],
            ...collect($data)->except('user_id')->all(),
        ]);

        return redirect()
            ->route('workspace.owners.show', ['workspace' => $workspace->slug, 'ownerProfile' => $profile->id])
            ->with('success', __('profiles.owner.created'));
    }

    public function show(Request $request, OwnerProfile $ownerProfile): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertMember($ownerProfile, $workspace);

        $isSelf = $user->id === $ownerProfile->user_id;
        abort_unless($isSelf || $user->can('view owner profiles'), 403);

        $canViewSensitive = $isSelf || $user->can('view owner sensitive data');

        $ownerProfile->load('user:id,first_name,last_name,email');

        return Inertia::render('Profiles/Owners/Show', [
            'owner' => $this->basicPayload($ownerProfile),
            // Absent entirely for unpermitted viewers — the fields never
            // reach the client at all.
            'sensitive' => $canViewSensitive ? $this->sensitivePayload($ownerProfile) : null,
            'can_manage' => $isSelf || $user->can('manage owner profiles'),
            'can_view_sensitive' => $canViewSensitive,
            'is_self' => $isSelf,
        ]);
    }

    public function update(Request $request, OwnerProfile $ownerProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertMember($ownerProfile, $workspace);

        $isSelf = $user->id === $ownerProfile->user_id;
        abort_unless($isSelf || $user->can('manage owner profiles'), 403);

        $data = $request->validate($this->fieldRules($ownerProfile));

        $ownerProfile->update($data);

        return back()->with('success', __('profiles.owner.updated'));
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Shared field rules for store + update. Everything is nullable so a
     * partial edit never wipes untouched fields; store defaults the enums
     * (id_type / payout_method) at the DB level when not provided.
     *
     * @return array<string, array<int, In|Unique|string>>
     */
    private function fieldRules(?OwnerProfile $profile): array
    {
        return [
            'phone' => ['nullable', 'string', 'max:30'],
            'alt_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'island' => ['nullable', 'string', 'max:120'],
            'id_type' => ['nullable', Rule::in(['national_id', 'passport'])],
            'id_number' => [
                'nullable', 'string', 'max:60',
                Rule::unique('owner_profiles', 'id_number')->ignore($profile?->getKey()),
            ],
            'id_expiry_date' => ['nullable', 'date'],
            'payout_method' => ['nullable', Rule::in(['bank_transfer', 'cash'])],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_number' => ['nullable', 'string', 'max:60'],
            'bank_account_holder' => ['nullable', 'string', 'max:120'],
            'payout_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * One index row: user identity + the profile's non-sensitive summary.
     *
     * @return array<string, mixed>
     */
    private function row(User $user): array
    {
        $profile = $user->ownerProfile;

        return [
            // DataTable rows key on `id`; profile-less owners fall back to a
            // user-derived key (they have no detail link anyway).
            'id' => data_get($profile, 'id') ?? "user-{$user->id}",
            'user' => [
                'id' => $user->id,
                'name' => $user->fullName(),
                'email' => $user->email,
            ],
            'profile_id' => $profile?->id,
            'phone' => $profile?->phone,
            'island' => $profile?->island,
            'created_at' => $profile?->created_at?->toIso8601String(),
        ];
    }

    /**
     * The non-sensitive show payload (safe for any permitted viewer).
     *
     * @return array<string, mixed>
     */
    private function basicPayload(OwnerProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'user' => [
                'id' => $profile->user->id,
                'name' => $profile->user->fullName(),
                'email' => $profile->user->email,
            ],
            'phone' => $profile->phone,
            'alt_phone' => $profile->alt_phone,
            'address' => $profile->address,
            'island' => $profile->island,
            'created_at' => $profile->created_at?->toIso8601String(),
        ];
    }

    /**
     * The sensitive payload — ID document + payout details. Built fresh on
     * every permitted request; never cached client-side beyond the page.
     *
     * @return array<string, mixed>
     */
    private function sensitivePayload(OwnerProfile $profile): array
    {
        /** @var Carbon|null $expiry */
        $expiry = $profile->id_expiry_date;

        return [
            'id_type' => $profile->id_type,
            'id_number' => $profile->id_number,
            'id_expiry_date' => $expiry?->toDateString(),
            'payout_method' => $profile->payout_method,
            'bank_name' => $profile->bank_name,
            'bank_account_number' => $profile->bank_account_number,
            'bank_account_holder' => $profile->bank_account_holder,
            'payout_notes' => $profile->payout_notes,
        ];
    }

    /**
     * A profile is only reachable through a workspace whose member list
     * contains its user — a foreign workspace gets a 404, never a leak.
     */
    private function assertMember(OwnerProfile $profile, Workspace $workspace): void
    {
        abort_unless($profile->user->belongsToWorkspace($workspace), 404);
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
