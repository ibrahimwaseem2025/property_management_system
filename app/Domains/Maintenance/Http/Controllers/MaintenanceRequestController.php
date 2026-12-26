<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Controllers;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Maintenance\Enums\MaintenanceCategory;
use App\Domains\Maintenance\Enums\MaintenancePriority;
use App\Domains\Maintenance\Enums\MaintenanceStatus;
use App\Domains\Maintenance\Exceptions\InvalidMaintenanceTransition;
use App\Domains\Maintenance\Exceptions\MaintenanceNotReportable;
use App\Domains\Maintenance\Exceptions\MaintenanceReporterNotAllowed;
use App\Domains\Maintenance\Http\Requests\AssignMaintenanceRequest;
use App\Domains\Maintenance\Http\Requests\CancelMaintenanceRequest;
use App\Domains\Maintenance\Http\Requests\ProgressUpdateRequest;
use App\Domains\Maintenance\Http\Requests\ReopenMaintenanceRequest;
use App\Domains\Maintenance\Http\Requests\ResolveMaintenanceRequest;
use App\Domains\Maintenance\Http\Requests\SetPortalVisibilityRequest;
use App\Domains\Maintenance\Http\Requests\StoreMaintenanceRequest;
use App\Domains\Maintenance\Http\Requests\TriageRequest;
use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceStatusHistory;
use App\Domains\Maintenance\Models\MaintenanceUpdate;
use App\Domains\Maintenance\Policies\MaintenanceRequestPolicy;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W5 — the STAFF maintenance surface over the ST-07 lifecycle:
 * branch-scoped reads (UD-01 via BranchAccess on the policy paths), the
 * submission (BR-80 reporter resolution + BR-81 branch derivation live in
 * MaintenanceLifecycle::submit), the operational transitions
 * (triage/assign/progress/resolve/reopen/close/cancel) and the BR-82
 * portal-visibility toggle.
 *
 * Controllers stay thin: authorization in the policy (+ BranchAccess),
 * lifecycle rules in MaintenanceLifecycle (the ONLY writer of the status
 * column, history, updates and approval stamps), HTTP shaping here.
 * Business validation failures map to 422 — never a 500.
 */
final class MaintenanceRequestController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view maintenance') || $user->can('manage maintenance');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $unrestricted = $branchAccess->isUnrestricted($user, $workspace->id);
        $visibleBranchIds = $unrestricted ? null : $branchAccess->branchIdsFor($user, $workspace->id);

        $maintenanceRequests = MaintenanceRequest::query()
            ->with([
                'branch:id,name',
                'property:id,property_code,name',
                'lease:id,lease_reference',
                'reporter:id,first_name,last_name',
                'assignee:id,first_name,last_name',
            ])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('maintenance_requests.branch_id', $visibleBranchIds))
            ->when($request->filled('status') && MaintenanceStatus::tryFrom((string) $request->input('status')) !== null, fn (Builder $q) => $q->where('status', (string) $request->input('status')))
            ->when($request->filled('priority') && MaintenancePriority::tryFrom((string) $request->input('priority')) !== null, fn (Builder $q) => $q->where('priority', (string) $request->input('priority')))
            ->when($request->filled('category') && MaintenanceCategory::tryFrom((string) $request->input('category')) !== null, fn (Builder $q) => $q->where('category', (string) $request->input('category')))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('maintenance_requests.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('maintenance_requests.branch_id', $requested);
            })
            ->when($request->filled('property_id'), fn (Builder $q) => $q->where('property_id', (int) $request->input('property_id')))
            ->when($request->filled('assigned_to_user_id'), fn (Builder $q) => $q->where('assigned_to_user_id', (int) $request->input('assigned_to_user_id')))
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where('title', $op, $like);
            })
            ->when($request->filled('created_from'), fn (Builder $q) => $q->whereDate('created_at', '>=', (string) $request->input('created_from')))
            ->when($request->filled('created_to'), fn (Builder $q) => $q->whereDate('created_at', '<=', (string) $request->input('created_to')))
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Maintenance/Index', [
            'requests' => [
                'data' => collect($maintenanceRequests->items())->map(fn (MaintenanceRequest $row): array => $this->row($row)),
                'current_page' => $maintenanceRequests->currentPage(),
                'last_page' => $maintenanceRequests->lastPage(),
                'total' => $maintenanceRequests->total(),
                'per_page' => $maintenanceRequests->perPage(),
            ],
            'filters' => [
                'q' => $request->string('q')->toString() ?: null,
                'status' => $request->string('status')->toString() ?: null,
                'priority' => $request->string('priority')->toString() ?: null,
                'category' => $request->string('category')->toString() ?: null,
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'property_id' => $request->filled('property_id') ? (int) $request->input('property_id') : null,
                'assigned_to_user_id' => $request->filled('assigned_to_user_id') ? (int) $request->input('assigned_to_user_id') : null,
                'created_from' => $request->string('created_from')->toString() ?: null,
                'created_to' => $request->string('created_to')->toString() ?: null,
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'can_manage' => $user->can('manage maintenance'),
            'can_record_costs' => $user->can('record maintenance costs'),
        ]);
    }

    public function store(StoreMaintenanceRequest $form, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($form);
        $user = $form->user();

        $property = Property::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) $form->validated('property_id'))
            ->first();
        abort_unless($property !== null, 404);

        $maintenanceRequest = $this->runSubmission(fn (): MaintenanceRequest => $lifecycle->submit($property, $user, [
            'category' => (string) $form->validated('category'),
            'priority' => $form->validated('priority') ?? 'normal',
            'title' => (string) $form->validated('title'),
            'description' => (string) $form->validated('description'),
        ]));

        $this->broadcastResourceChanged('maintenance', 'created', $maintenanceRequest->id, $maintenanceRequest->workspace_id);

        return back()->with('success', __('maintenance.created'));
    }

    public function show(Request $request, MaintenanceRequest $maintenanceRequest): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        // The staff detail row must not be disclosed to a viewer without
        // the read permission or outside the branch allow-list → 404.
        $allowed = ($user->can('view maintenance') || $user->can('manage maintenance'))
            && (new MaintenanceRequestPolicy)->view($user, $maintenanceRequest, $workspace);
        abort_unless($allowed, 404);

        $maintenanceRequest->load([
            'branch:id,name',
            'property:id,property_code,name',
            'lease:id,lease_reference',
            'reporter:id,first_name,last_name',
            'assignee:id,first_name,last_name',
            'costs',
            'statusHistory',
        ]);

        return Inertia::render('Maintenance/Show', [
            'request' => $this->detail($maintenanceRequest),
            'updates' => $maintenanceRequest->updatesFor('staff')->map(fn (MaintenanceUpdate $update): array => $this->updateRow($update))->all(),
            'costs' => $maintenanceRequest->costs->map(fn (MaintenanceCost $cost): array => $this->costRow($cost))->all(),
            'status_history' => $maintenanceRequest->statusHistory->map(fn (MaintenanceStatusHistory $history): array => [
                'id' => $history->id,
                'old_status' => $history->old_status,
                'new_status' => $history->new_status,
                'changed_by_user_id' => $history->changed_by_user_id,
                'reason' => $history->reason,
                'created_at' => $history->created_at?->toISOString(),
            ])->all(),
            'can_manage' => $user->can('manage maintenance'),
            'can_record_costs' => $user->can('record maintenance costs'),
            'can_approve_cost' => $user->can('record maintenance costs'),
        ]);
    }

    public function triage(TriageRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->assertManage($form, $maintenanceRequest);

        $this->runTransition(fn () => $lifecycle->triage($maintenanceRequest, $user, $form->validated('note')), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.triaged'));
    }

    public function assign(AssignMaintenanceRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($form);
        $user = $this->assertManage($form, $maintenanceRequest);

        $assignee = User::query()
            ->whereKey((int) $form->validated('assignee_user_id'))
            ->whereHas('workspaces', fn (Builder $q) => $q->whereKey($workspace->id))
            ->first();
        abort_unless($assignee !== null, 404);

        $this->runTransition(fn () => $lifecycle->assign($maintenanceRequest, $user, $assignee, $form->validated('note')), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.assigned'));
    }

    public function progress(ProgressUpdateRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->assertManage($form, $maintenanceRequest);

        // The service does NOT assert the staff actor — the `manage
        // maintenance` policy gate above is the HTTP-side staff gate.
        $this->runTransition(fn () => $lifecycle->progress(
            $maintenanceRequest,
            $user,
            (string) $form->validated('body'),
            (string) ($form->validated('visibility') ?? 'public'),
        ), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.progressed'));
    }

    public function resolve(ResolveMaintenanceRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->assertManage($form, $maintenanceRequest);

        $this->runTransition(fn () => $lifecycle->resolve(
            $maintenanceRequest,
            $user,
            (string) $form->validated('resolution_notes'),
            $form->validated('body'),
        ), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.resolved'));
    }

    public function reopen(ReopenMaintenanceRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->assertManage($form, $maintenanceRequest);

        $this->runTransition(fn () => $lifecycle->reopen($maintenanceRequest, $user, (string) $form->validated('body')), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.reopened'));
    }

    public function close(Request $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->assertManage($form, $maintenanceRequest);

        $this->runTransition(fn () => $lifecycle->close($maintenanceRequest, $user), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.closed'));
    }

    public function cancel(CancelMaintenanceRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->assertManage($form, $maintenanceRequest);

        $this->runTransition(fn () => $lifecycle->cancel($maintenanceRequest, $user, (string) $form->validated('reason')), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.cancelled'));
    }

    public function visibility(SetPortalVisibilityRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->assertManage($form, $maintenanceRequest);

        $this->runTransition(fn () => $lifecycle->setPortalVisibility(
            $maintenanceRequest,
            $user,
            (bool) $form->validated('is_owner_visible'),
            (bool) $form->validated('is_client_visible'),
        ), $maintenanceRequest);

        return $this->mutated($maintenanceRequest, __('maintenance.visibility_updated'));
    }

    // ── Internals ────────────────────────────────────────────────────────

    private function assertManage(Request $form, MaintenanceRequest $maintenanceRequest): User
    {
        $workspace = $this->currentTenant($form);
        $user = $form->user();

        // A row the actor may not see (no permission, foreign workspace or
        // a cross-branch row for restricted staff) is a 404, never a 403 leak.
        abort_unless((new MaintenanceRequestPolicy)->manage($user, $maintenanceRequest, $workspace), 404);

        return $user;
    }

    private function mutated(MaintenanceRequest $maintenanceRequest, string $message): RedirectResponse
    {
        $this->broadcastResourceChanged('maintenance', 'updated', $maintenanceRequest->id, $maintenanceRequest->workspace_id);

        return back()->with('success', $message);
    }

    private function runSubmission(callable $operation): MaintenanceRequest
    {
        try {
            return $operation();
        } catch (MaintenanceReporterNotAllowed|MaintenanceNotReportable $exception) {
            // BR-80: a portal/staff actor with no relationship to the
            // property is a business-rule failure, not a server error.
            throw ValidationException::withMessages(['property_id' => $exception->getMessage()]);
        }
    }

    /**
     * The ST-07 transition map is authoritative: an illegal move is a
     * business validation failure (422), never a 500. The service's own
     * ValidationException bubbles untouched.
     */
    private function runTransition(callable $operation, MaintenanceRequest $maintenanceRequest): void
    {
        try {
            $operation();
        } catch (InvalidMaintenanceTransition|MaintenanceNotReportable $exception) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }

    private function row(MaintenanceRequest $row): array
    {
        return [
            'id' => $row->id,
            'category' => $row->category->value,
            'priority' => $row->priority->value,
            'status' => $row->status->value,
            'title' => $row->title,
            'description' => $row->description,
            'branch' => $row->branch->only(['id', 'name']),
            'property' => $row->property->only(['id', 'property_code', 'name']),
            'lease' => $row->lease?->only(['id', 'lease_reference']),
            'reported_by' => $row->reporter->only(['id', 'first_name', 'last_name']),
            'assigned_to' => $row->assignee?->only(['id', 'first_name', 'last_name']),
            'is_owner_visible' => $row->is_owner_visible,
            'is_client_visible' => $row->is_client_visible,
            'triaged_at' => $row->triaged_at?->toISOString(),
            'resolved_at' => $row->resolved_at?->toISOString(),
            'closed_at' => $row->closed_at?->toISOString(),
            'created_at' => $row->created_at?->toISOString(),
        ];
    }

    private function detail(MaintenanceRequest $maintenanceRequest): array
    {
        return [
            ...$this->row($maintenanceRequest),
            'resolution_notes' => $maintenanceRequest->resolution_notes,
        ];
    }

    private function updateRow(MaintenanceUpdate $update): array
    {
        return [
            'id' => $update->id,
            'author_user_id' => $update->author_user_id,
            'visibility' => $update->visibility->value,
            'from_status' => $update->from_status,
            'to_status' => $update->to_status,
            'body' => $update->body,
            'created_at' => $update->created_at?->toISOString(),
        ];
    }

    private function costRow(MaintenanceCost $cost): array
    {
        return [
            'id' => $cost->id,
            'amount' => $cost->amount,
            'description' => $cost->description,
            'vendor' => $cost->vendor,
            'reference' => $cost->reference,
            'recorded_by_user_id' => $cost->recorded_by_user_id,
            'approved_by_user_id' => $cost->approved_by_user_id,
            'approved_at' => $cost->approved_at?->toISOString(),
        ];
    }
}
