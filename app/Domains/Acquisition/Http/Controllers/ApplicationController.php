<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Controllers;

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Exceptions\InvalidApplicationTransition;
use App\Domains\Acquisition\Http\Requests\ApproveApplicationRequest;
use App\Domains\Acquisition\Http\Requests\RejectApplicationRequest;
use App\Domains\Acquisition\Http\Requests\RequestInformationRequest;
use App\Domains\Acquisition\Http\Requests\WithdrawApplicationRequest;
use App\Domains\Acquisition\Models\ApplicationStatusHistory;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Policies\RentalApplicationPolicy;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Branches\Services\BranchAccess;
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
 * W1 — the STAFF application pipeline (review workflow) over the
 * ApplicationLifecycle ST-03 state machine: branch-scoped queue reads
 * (UD-01 via BranchAccess) and the review / request-information /
 * resume-review / approve / reject / withdraw transitions. The lifecycle
 * owns every status write (and the reservation walk); business failures
 * map to 422; denied rows 404; missing list permission 403 (07 §8).
 */
final class ApplicationController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage applications'), 403);

        $branchAccess = app(BranchAccess::class);
        $visibleBranchIds = $branchAccess->branchIdsFor($user, $workspace->id);

        $applications = RentalApplication::query()
            ->with([
                'branch:id,name',
                'listing:id,listing_reference,title',
                'clientProfile.user:id,first_name,last_name',
            ])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('rental_applications.branch_id', $visibleBranchIds))
            ->when($request->filled('status') && ApplicationStatus::tryFrom((string) $request->input('status')) !== null, fn (Builder $q) => $q->status(ApplicationStatus::from((string) $request->input('status'))))
            ->when($request->filled('listing_id'), fn (Builder $q) => $q->where('listing_id', (int) $request->input('listing_id')))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('rental_applications.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('rental_applications.branch_id', $requested);
            })
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('application_reference', $op, $like)
                        ->orWhere('message', $op, $like);
                });
            })
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Acquisition/Applications/Index', [
            'applications' => [
                'data' => collect($applications->items())->map(fn (RentalApplication $row): array => $this->row($row)),
                'current_page' => $applications->currentPage(),
                'last_page' => $applications->lastPage(),
                'total' => $applications->total(),
                'per_page' => $applications->perPage(),
            ],
            'filters' => [
                'q' => $request->string('q')->toString() ?: null,
                'status' => $request->string('status')->toString() ?: null,
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'listing_id' => $request->filled('listing_id') ? (int) $request->input('listing_id') : null,
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
        ]);
    }

    public function show(Request $request, RentalApplication $rentalApplication): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new RentalApplicationPolicy)->view($user, $rentalApplication, $workspace), 404);

        $rentalApplication->load([
            'branch:id,name',
            'listing:id,listing_reference,title',
            'clientProfile.user:id,first_name,last_name',
            'unit:id,unit_code',
            'assignedTo:id,first_name,last_name',
            'reviewer:id,first_name,last_name',
            'lease:id,lease_reference,status',
        ]);

        return Inertia::render('Acquisition/Applications/Show', [
            'application' => $this->detail($rentalApplication),
            'can' => $this->actionFlags($user, $rentalApplication),
        ]);
    }

    public function review(Request $request, RentalApplication $rentalApplication, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->authorizeManage($request, $rentalApplication);

        $this->runTransition(fn () => $lifecycle->beginReview($rentalApplication, $user));

        $this->broadcastResourceChanged('applications', 'updated', $rentalApplication->id, $rentalApplication->workspace_id);

        return back()->with('success', __('acquisition.application.review_started'));
    }

    public function requestInformation(Request $request, RentalApplication $rentalApplication, RequestInformationRequest $form, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->authorizeManage($request, $rentalApplication);

        $note = (string) $form->validatedFields()['note'];

        $this->runTransition(fn () => $lifecycle->requestInformation($rentalApplication, $user, $note), 'note');

        $this->broadcastResourceChanged('applications', 'updated', $rentalApplication->id, $rentalApplication->workspace_id);

        return back()->with('success', __('acquisition.application.information_requested'));
    }

    public function resumeReview(Request $request, RentalApplication $rentalApplication, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->authorizeManage($request, $rentalApplication);

        $this->runTransition(fn () => $lifecycle->resumeReview($rentalApplication, $user));

        $this->broadcastResourceChanged('applications', 'updated', $rentalApplication->id, $rentalApplication->workspace_id);

        return back()->with('success', __('acquisition.application.review_resumed'));
    }

    public function approve(Request $request, RentalApplication $rentalApplication, ApproveApplicationRequest $form, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->authorizeManage($request, $rentalApplication);

        $note = $form->validatedFields()['note'] ?? null;

        $this->runTransition(fn () => $lifecycle->approve($rentalApplication, $user, $note === null ? null : (string) $note));

        $this->broadcastResourceChanged('applications', 'updated', $rentalApplication->id, $rentalApplication->workspace_id);

        return back()->with('success', __('acquisition.application.approved'));
    }

    public function reject(Request $request, RentalApplication $rentalApplication, RejectApplicationRequest $form, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->authorizeManage($request, $rentalApplication);

        $reason = (string) $form->validatedFields()['reason'];

        $this->runTransition(fn () => $lifecycle->reject($rentalApplication, $user, $reason), 'reason');

        $this->broadcastResourceChanged('applications', 'updated', $rentalApplication->id, $rentalApplication->workspace_id);

        return back()->with('success', __('acquisition.application.rejected'));
    }

    public function withdraw(Request $request, RentalApplication $rentalApplication, WithdrawApplicationRequest $form, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $user = $this->authorizeManage($request, $rentalApplication);

        $reason = $form->validatedFields()['reason'] ?? null;

        $this->runTransition(fn () => $lifecycle->withdraw($rentalApplication, $user, $reason === null ? null : (string) $reason));

        $this->broadcastResourceChanged('applications', 'updated', $rentalApplication->id, $rentalApplication->workspace_id);

        return back()->with('success', __('acquisition.application.withdrawn'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * The approved ST-03 map is authoritative: an illegal move is a
     * business validation failure, not a server error (07 §9).
     */
    private function runTransition(callable $operation, string $field = 'status'): void
    {
        try {
            $operation();
        } catch (InvalidApplicationTransition $exception) {
            throw ValidationException::withMessages([
                $field => $exception->getMessage(),
            ]);
        }
    }

    private function authorizeManage(Request $request, RentalApplication $application): User
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new RentalApplicationPolicy)->manage($user, $application, $workspace), 404);

        return $user;
    }

    /**
     * The queue page's per-status action flags (01 §F `can_*`).
     *
     * @return array<string, bool>
     */
    private function actionFlags(User $user, RentalApplication $application): array
    {
        $canManage = (new RentalApplicationPolicy)->manage($user, $application) && $user->can('manage applications');

        return [
            'manage' => $canManage,
            'review' => $canManage && $application->status === ApplicationStatus::Submitted,
            'request_information' => $canManage && $application->status === ApplicationStatus::UnderReview,
            'resume_review' => $canManage && $application->status === ApplicationStatus::AdditionalInformationRequired,
            'approve' => $canManage && $application->status === ApplicationStatus::UnderReview,
            'reject' => $canManage && $application->status === ApplicationStatus::UnderReview,
            'withdraw' => $canManage && $application->isOpen(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(RentalApplication $row): array
    {
        return [
            'id' => $row->id,
            'application_reference' => $row->application_reference,
            'status' => $row->status->value,
            'source' => $row->source->value,
            'requested_start_date' => $row->requested_start_date->toDateString(),
            'requested_duration_months' => $row->requested_duration_months,
            'offered_monthly_rent' => $row->offered_monthly_rent,
            'currency_code' => $row->currency_code,
            'submitted_at' => $row->submitted_at->toISOString(),
            'branch' => $row->branch->only(['id', 'name']),
            'listing' => $row->listing->only(['id', 'listing_reference', 'title']),
            'client_profile' => [
                'id' => $row->client_profile_id,
                'user' => $row->clientProfile->user->only(['id', 'first_name', 'last_name']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(RentalApplication $application): array
    {
        return [
            ...$this->row($application),
            'message' => $application->message,
            'decision_reason' => $application->decision_reason,
            'assigned_to' => $application->assignedTo?->only(['id', 'first_name', 'last_name']),
            'reviewed_by' => $application->reviewer?->only(['id', 'first_name', 'last_name']),
            'property_unit' => $application->unit->only(['id', 'unit_code']),
            'lease' => $application->lease?->only(['id', 'lease_reference', 'status']),
            'status_history' => $application->statusHistory()->chronological()->get()
                ->map(fn (ApplicationStatusHistory $row): array => [
                    'id' => $row->id,
                    'old_status' => $row->old_status,
                    'new_status' => $row->new_status,
                    'changed_by_user_id' => $row->changed_by_user_id,
                    'reason' => $row->reason,
                    'created_at' => $row->created_at?->toISOString(),
                ])->all(),
        ];
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }
}
