<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Controllers;

use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Enums\ViewingStatus;
use App\Domains\Viewings\Exceptions\InvalidViewingTransition;
use App\Domains\Viewings\Http\Requests\AssignEscortRequest;
use App\Domains\Viewings\Http\Requests\CancelViewingRequest;
use App\Domains\Viewings\Http\Requests\CompleteViewingRequest;
use App\Domains\Viewings\Http\Requests\NoShowViewingRequest;
use App\Domains\Viewings\Http\Requests\RescheduleViewingRequest;
use App\Domains\Viewings\Http\Requests\StoreViewingRequest;
use App\Domains\Viewings\Http\Requests\ViewingFeedbackRequest;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedback;
use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use App\Domains\Viewings\Policies\ViewingPolicy;
use App\Domains\Viewings\Services\ViewingLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W2 — the STAFF viewing surface (02-VIEWINGS-HTTP.md): the branch-scoped
 * calendar/list (UD-01 via BranchAccess), scheduling over the ST-04
 * lifecycle, and every staff transition + the feedback lane. Thin
 * controller: authorization in ViewingPolicy (+ BranchAccess on the staff
 * paths), lifecycle rules in ViewingLifecycle, HTTP shaping here.
 *
 * Business validation failures — service ValidationException (BR-40/41/42,
 * BR-44 minimum, empty reason) AND the typed InvalidViewingTransition —
 * map to 422, never a 500. Every successful mutation broadcasts
 * ResourceChanged on the workspace channel.
 */
final class ViewingController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage viewings'), 403);

        $request->validate([
            'status' => ['nullable', 'string'],
            'branch_id' => ['nullable', 'integer'],
            'staff_user_id' => ['nullable', 'integer'],
            'listing_id' => ['nullable', 'integer'],
            'client_profile_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $branchAccess = app(BranchAccess::class);
        $unrestricted = $branchAccess->isUnrestricted($user, $workspace->id);
        $visibleBranchIds = $unrestricted ? null : $branchAccess->branchIdsFor($user, $workspace->id);

        $status = (string) $request->string('status')->toString();
        $statusFilter = $status !== '' && in_array($status, array_column(ViewingStatus::cases(), 'value'), true)
            ? $status
            : null;

        $viewings = Viewing::query()
            ->with([
                'branch:id,name',
                'listing:id,listing_reference,title',
                'property:id,property_code,name',
                'unit:id,unit_code',
                'clientProfile:id,workspace_id,user_id',
                'clientProfile.user:id,first_name,last_name',
                'staff:id,first_name,last_name',
                'feedback:id,viewing_id,interested,sentiment',
                'feedback.categories:id,code',
            ])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('viewings.branch_id', $visibleBranchIds))
            ->when($statusFilter !== null, fn (Builder $q) => $q->where('status', $statusFilter))
            ->when($request->filled('staff_user_id'), fn (Builder $q) => $q->where('viewings.staff_user_id', (int) $request->input('staff_user_id')))
            ->when($request->filled('listing_id'), fn (Builder $q) => $q->where('viewings.listing_id', (int) $request->input('listing_id')))
            ->when($request->filled('client_profile_id'), fn (Builder $q) => $q->where('viewings.client_profile_id', (int) $request->input('client_profile_id')))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('viewings.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('viewings.branch_id', $requested);
            })
            ->when($request->filled('from'), fn (Builder $q) => $q->where('scheduled_at', '>=', $request->date('from')->startOfDay()))
            ->when($request->filled('to'), fn (Builder $q) => $q->where('scheduled_at', '<=', $request->date('to')->endOfDay()))
            ->orderBy('scheduled_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Viewings/Index', [
            'viewings' => [
                'data' => collect($viewings->items())->map(fn (Viewing $row): array => $this->row($row)),
                'current_page' => $viewings->currentPage(),
                'last_page' => $viewings->lastPage(),
                'total' => $viewings->total(),
                'per_page' => $viewings->perPage(),
            ],
            'filters' => [
                'status' => $statusFilter,
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'staff_user_id' => $request->filled('staff_user_id') ? (int) $request->input('staff_user_id') : null,
                'listing_id' => $request->filled('listing_id') ? (int) $request->input('listing_id') : null,
                'client_profile_id' => $request->filled('client_profile_id') ? (int) $request->input('client_profile_id') : null,
                'from' => $request->filled('from') ? (string) $request->input('from') : null,
                'to' => $request->filled('to') ? (string) $request->input('to') : null,
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'can_complete' => $user->can('record viewing feedback'),
            'feedback_categories' => $this->feedbackCategories(),
        ]);
    }

    public function store(StoreViewingRequest $request, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage viewings'), 403);

        $data = $request->validated();

        // The FormRequest pinned the listing to the active workspace; the
        // SCHEDULER's branch allow-list still gates WHO can book it.
        $listing = PropertyListing::query()->findOrFail((int) $data['listing_id']);
        abort_unless(
            app(BranchAccess::class)->canAccess($user, $listing->branch_id, (int) $workspace->id),
            404,
        );

        $client = ClientProfile::query()->findOrFail((int) $data['client_profile_id']);
        $escort = isset($data['staff_user_id']) ? User::query()->findOrFail((int) $data['staff_user_id']) : null;
        $inquiry = isset($data['inquiry_id'])
            ? ClientInquiry::query()->findOrFail((int) $data['inquiry_id'])
            : null;

        $viewing = $this->runLifecycle(fn (): Viewing => $lifecycle->schedule(
            $listing,
            $client,
            Carbon::parse((string) $data['scheduled_at']),
            $escort,
            $user,
            $inquiry,
            $data['notes'] ?? null,
        ));

        $this->broadcastResourceChanged('viewings', 'created', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.scheduled'));
    }

    public function show(Request $request, Viewing $viewing): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->view($user, $viewing, $workspace), 404);

        $viewing->load([
            'branch:id,name',
            'listing:id,listing_reference,title',
            'property:id,property_code,name',
            'unit:id,unit_code',
            'clientProfile:id,workspace_id,user_id',
            'clientProfile.user:id,first_name,last_name',
            'staff:id,first_name,last_name',
            'feedback.categories:id,code',
        ]);

        return Inertia::render('Viewings/Show', [
            'viewing' => $this->detail($viewing),
            'can_complete' => $user->can('record viewing feedback'),
            'feedback_categories' => $this->feedbackCategories(),
        ]);
    }

    public function confirm(Request $request, Viewing $viewing, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->manage($user, $viewing, $workspace), 404);

        $this->runLifecycle(fn (): Viewing => tap($viewing, fn () => $lifecycle->confirm($viewing, $user)));

        $this->broadcastResourceChanged('viewings', 'updated', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.confirmed'));
    }

    public function reschedule(RescheduleViewingRequest $request, Viewing $viewing, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->manage($user, $viewing, $workspace), 404);

        $data = $request->validated();

        $this->runLifecycle(fn (): Viewing => tap($viewing, fn () => $lifecycle->reschedule(
            $viewing,
            Carbon::parse((string) $data['scheduled_at']),
            $user,
            $data['reason'] ?? null,
        )));

        $this->broadcastResourceChanged('viewings', 'updated', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.rescheduled'));
    }

    public function assignEscort(AssignEscortRequest $request, Viewing $viewing, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->manage($user, $viewing, $workspace), 404);

        $escort = User::query()->findOrFail((int) $request->validated('staff_user_id'));

        $this->runLifecycle(fn (): Viewing => tap($viewing, fn () => $lifecycle->assignEscort($viewing, $escort, $user)));

        $this->broadcastResourceChanged('viewings', 'updated', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.escort_assigned'));
    }

    public function complete(CompleteViewingRequest $request, Viewing $viewing, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->complete($user, $viewing, $workspace), 404);

        $data = $request->validated();
        $feedback = isset($data['feedback']) && is_array($data['feedback'])
            ? [
                'interested' => $data['feedback']['interested'] ?? null,
                'sentiment' => $data['feedback']['sentiment'] ?? null,
                'comments' => $data['feedback']['comments'] ?? null,
                'ownerSummary' => $data['feedback']['owner_summary'] ?? null,
            ]
            : null;

        $this->runLifecycle(fn (): Viewing => tap($viewing, fn () => $lifecycle->complete(
            $viewing,
            $user,
            isset($data['completed_at']) ? Carbon::parse((string) $data['completed_at']) : null,
            $feedback,
        )));

        $this->broadcastResourceChanged('viewings', 'updated', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.completed'));
    }

    public function recordFeedback(ViewingFeedbackRequest $request, Viewing $viewing, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->recordFeedback($user, $viewing, $workspace), 404);

        $data = $request->validated();

        $feedback = $this->runLifecycle(fn (): ViewingFeedback => $lifecycle->recordFeedback($viewing, [
            'interested' => (bool) $data['interested'],
            'sentiment' => $data['sentiment'] ?? null,
            'comments' => $data['comments'] ?? null,
            'ownerSummary' => $data['owner_summary'] ?? null,
        ], $user));

        // The standardised reasons ride the pivot; the service owns the ONE
        // feedback row (BR-44/UNIQUE(viewing_id)), the controller owns the
        // category sync (ids already validated as active reference rows).
        if (array_key_exists('category_ids', $data) && is_array($data['category_ids'])) {
            $feedback->categories()->sync(array_map(intval(...), $data['category_ids']));
        }

        $this->broadcastResourceChanged('viewings', 'updated', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.feedback_recorded'));
    }

    public function cancel(CancelViewingRequest $request, Viewing $viewing, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->manage($user, $viewing, $workspace), 404);

        $reason = (string) $request->validated('reason');

        $this->runLifecycle(fn (): Viewing => tap($viewing, fn () => $lifecycle->cancel($viewing, $user, $reason)));

        $this->broadcastResourceChanged('viewings', 'updated', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.cancelled'));
    }

    public function noShow(NoShowViewingRequest $request, Viewing $viewing, ViewingLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new ViewingPolicy)->manage($user, $viewing, $workspace), 404);

        $reason = $request->validated('reason');

        $this->runLifecycle(fn (): Viewing => tap($viewing, fn () => $lifecycle->markNoShow($viewing, $user, $reason)));

        $this->broadcastResourceChanged('viewings', 'updated', $viewing->id, $viewing->workspace_id);

        return back()->with('success', __('viewings.no_show_recorded'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * The approved ST-04 transition map is authoritative: an illegal move is
     * a business validation failure, not a server error. Service
     * ValidationException bubbles as-is (422).
     */
    private function runLifecycle(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (InvalidViewingTransition $exception) {
            throw ValidationException::withMessages([
                'status' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return list<array{id: int, code: string, label: string}>
     */
    private function feedbackCategories(): array
    {
        return ViewingFeedbackCategory::query()
            ->active()
            ->get()
            ->map(fn (ViewingFeedbackCategory $category): array => [
                'id' => $category->id,
                'code' => $category->code,
                'label' => $category->label,
            ])
            ->all();
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Viewing $viewing): array
    {
        return [
            'id' => $viewing->id,
            'viewing_reference' => $viewing->viewing_reference,
            'status' => $viewing->status->value,
            'scheduled_at' => $viewing->scheduled_at?->toISOString(),
            'completed_at' => $viewing->completed_at?->toISOString(),
            'branch' => $viewing->branch->only(['id', 'name']),
            'listing' => $viewing->listing->only(['id', 'listing_reference', 'title']),
            'property' => $viewing->property->only(['id', 'property_code', 'name']),
            'unit' => $viewing->unit->only(['id', 'unit_code']),
            'client_profile' => [
                'id' => $viewing->clientProfile->id,
                'display_name' => $viewing->clientProfile->user->fullName(),
            ],
            'staff' => $viewing->staff !== null ? $viewing->staff->only(['id', 'first_name', 'last_name']) : null,
            'feedback' => $viewing->feedback !== null ? [
                'interested' => $viewing->feedback->interested,
                'sentiment' => $viewing->feedback->sentiment?->value,
                'categories' => $viewing->feedback->categories->pluck('code')->values()->all(),
            ] : null,
        ];
    }

    /**
     * The staff-only detail: adds the private notes, the cancellation
     * reason, the inquiry link, the append-only history walk and the FULL
     * feedback (verbatim comments included — staff surface, never owner).
     *
     * @return array<string, mixed>
     */
    private function detail(Viewing $viewing): array
    {
        return [
            ...$this->row($viewing),
            'staff_notes' => $viewing->staff_notes,
            'cancellation_reason' => $viewing->cancellation_reason,
            'inquiry_id' => $viewing->inquiry_id,
            'status_history' => $viewing->statusHistory()->orderBy('id')->get()->map(fn ($row): array => [
                'id' => $row->id,
                'old_status' => $row->old_status,
                'new_status' => $row->new_status,
                'changed_by_user_id' => $row->changed_by_user_id,
                'reason' => $row->reason,
                'created_at' => $row->created_at?->toISOString(),
            ])->all(),
            'feedback' => $viewing->feedback !== null ? [
                'id' => $viewing->feedback->id,
                'interested' => $viewing->feedback->interested,
                'sentiment' => $viewing->feedback->sentiment?->value,
                'comments' => $viewing->feedback->comments,
                'owner_summary' => $viewing->feedback->owner_summary,
                'category_ids' => $viewing->feedback->categories->pluck('id')->values()->all(),
                'recorded_by_user_id' => $viewing->feedback->recorded_by_user_id,
                'submitted_by_client_profile_id' => $viewing->feedback->submitted_by_client_profile_id,
            ] : null,
        ];
    }
}
