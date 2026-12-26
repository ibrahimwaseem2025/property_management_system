<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Controllers;

use App\Domains\Acquisition\Enums\InquirySource;
use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Exceptions\InvalidInquiryTransition;
use App\Domains\Acquisition\Http\Requests\AssignInquiryRequest;
use App\Domains\Acquisition\Http\Requests\CloseInquiryRequest;
use App\Domains\Acquisition\Http\Requests\IdentifyInquiryRequest;
use App\Domains\Acquisition\Http\Requests\StoreInquiryRequest;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\InquiryStatusHistory;
use App\Domains\Acquisition\Policies\ClientInquiryPolicy;
use App\Domains\Acquisition\Services\InquiryLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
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
 * W1 — the STAFF inquiry surface (receptionist / specialist queue) over
 * the InquiryLifecycle state machine: branch-scoped reads (UD-01 via
 * BranchAccess), the intake (walk-in + portal-linked), and the
 * identify / assign / progress / close transitions. Business failures map
 * to 422; denied rows 404; missing list permission 403 (07 §8).
 *
 * Controllers stay thin: authorization here + the policy, lifecycle rules
 * in InquiryLifecycle, HTTP shaping here. No status is ever assigned.
 */
final class InquiryController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view inquiries') || $user->can('manage inquiries');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $visibleBranchIds = $branchAccess->branchIdsFor($user, $workspace->id);

        $inquiries = ClientInquiry::query()
            ->with(['branch:id,name', 'listing:id,listing_reference', 'assignedTo:id,first_name,last_name'])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('client_inquiries.branch_id', $visibleBranchIds))
            ->when($request->filled('status') && InquiryStatus::tryFrom((string) $request->input('status')) !== null, fn (Builder $q) => $q->status(InquiryStatus::from((string) $request->input('status'))))
            ->when($request->filled('source') && InquirySource::tryFrom((string) $request->input('source')) !== null, fn (Builder $q) => $q->where('source', InquirySource::from((string) $request->input('source'))))
            ->when($request->filled('assigned_to_user_id'), fn (Builder $q) => $q->where('assigned_to_user_id', (int) $request->input('assigned_to_user_id')))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('client_inquiries.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('client_inquiries.branch_id', $requested);
            })
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('inquiry_reference', $op, $like)
                        ->orWhere('contact_name', $op, $like)
                        ->orWhere('subject', $op, $like);
                });
            })
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Acquisition/Inquiries/Index', [
            'inquiries' => [
                'data' => collect($inquiries->items())->map(fn (ClientInquiry $row): array => $this->row($row)),
                'current_page' => $inquiries->currentPage(),
                'last_page' => $inquiries->lastPage(),
                'total' => $inquiries->total(),
                'per_page' => $inquiries->perPage(),
            ],
            'filters' => [
                'q' => $request->string('q')->toString() ?: null,
                'status' => $request->string('status')->toString() ?: null,
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'source' => $request->string('source')->toString() ?: null,
                'assigned_to_user_id' => $request->filled('assigned_to_user_id') ? (int) $request->input('assigned_to_user_id') : null,
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'can_manage' => $user->can('manage inquiries'),
        ]);
    }

    public function show(Request $request, ClientInquiry $clientInquiry): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertView($user, $workspace, $clientInquiry);

        $clientInquiry->load([
            'branch:id,name',
            'listing:id,listing_reference',
            'property:id,property_code,name',
            'assignedTo:id,first_name,last_name',
        ]);

        return Inertia::render('Acquisition/Inquiries/Show', [
            'inquiry' => $this->detail($clientInquiry),
            'can_manage' => $user->can('manage inquiries'),
        ]);
    }

    public function store(Request $request, StoreInquiryRequest $form, InquiryLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage inquiries'), 403);

        $data = $form->validatedFields();

        // UD-01: the created inquiry's branch (resolved in the service's
        // documented order) must be inside the actor's allow-list — checked
        // BEFORE anything is written.
        $this->authorizeCreationBranch($workspace, $user, $data);

        $inquiry = $lifecycle->create($workspace, $this->lifecycleData($data), $user);

        $this->broadcastResourceChanged('inquiries', 'created', $inquiry->id, $inquiry->workspace_id);

        return back()->with('success', __('acquisition.inquiry.created'));
    }

    public function identify(Request $request, ClientInquiry $clientInquiry, IdentifyInquiryRequest $form, InquiryLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertManage($user, $workspace, $clientInquiry);

        $data = $form->validatedFields();
        $clientProfile = ClientProfile::query()->findOrFail((int) $data['client_profile_id']);

        $this->runTransition(fn () => $lifecycle->identify($clientInquiry, $clientProfile, $user), 'client_profile_id');

        $this->broadcastResourceChanged('inquiries', 'updated', $clientInquiry->id, $clientInquiry->workspace_id);

        return back()->with('success', __('acquisition.inquiry.identified'));
    }

    public function assign(Request $request, ClientInquiry $clientInquiry, AssignInquiryRequest $form, InquiryLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertManage($user, $workspace, $clientInquiry);

        $data = $form->validatedFields();
        $staff = User::query()->findOrFail((int) $data['assigned_to_user_id']);

        $this->runTransition(fn () => $lifecycle->assign($clientInquiry, $staff, $user), 'status');

        $this->broadcastResourceChanged('inquiries', 'updated', $clientInquiry->id, $clientInquiry->workspace_id);

        return back()->with('success', __('acquisition.inquiry.assigned'));
    }

    public function progress(Request $request, ClientInquiry $clientInquiry, InquiryLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertManage($user, $workspace, $clientInquiry);

        $this->runTransition(fn () => $lifecycle->beginProgress($clientInquiry, $user), 'status');

        $this->broadcastResourceChanged('inquiries', 'updated', $clientInquiry->id, $clientInquiry->workspace_id);

        return back()->with('success', __('acquisition.inquiry.progressed'));
    }

    public function close(Request $request, ClientInquiry $clientInquiry, CloseInquiryRequest $form, InquiryLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertManage($user, $workspace, $clientInquiry);

        $reason = (string) $form->validatedFields()['reason'];

        $this->runTransition(fn () => $lifecycle->close($clientInquiry, $user, $reason), 'reason');

        $this->broadcastResourceChanged('inquiries', 'updated', $clientInquiry->id, $clientInquiry->workspace_id);

        return back()->with('success', __('acquisition.inquiry.closed'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * The approved transition map is authoritative: an illegal move is a
     * business validation failure, not a server error (07 §9).
     */
    private function runTransition(callable $operation, string $field): void
    {
        try {
            $operation();
        } catch (InvalidInquiryTransition $exception) {
            throw ValidationException::withMessages([
                $field => $exception->getMessage(),
            ]);
        }
    }

    private function assertView(User $user, Workspace $workspace, ClientInquiry $inquiry): void
    {
        abort_unless((new ClientInquiryPolicy)->view($user, $inquiry, $workspace), 404);
    }

    private function assertManage(User $user, Workspace $workspace, ClientInquiry $inquiry): void
    {
        abort_unless((new ClientInquiryPolicy)->manage($user, $inquiry, $workspace), 404);
    }

    /**
     * The created inquiry's branch, resolved in the service's documented
     * order (explicit → listing → client profile → the workspace's first
     * active branch) — used ONLY as the authorization input for the UD-01
     * gate; the resolution itself stays in InquiryLifecycle.
     *
     * @param  array<string, mixed>  $data
     */
    private function authorizeCreationBranch(Workspace $workspace, User $user, array $data): void
    {
        $branchAccess = app(BranchAccess::class);

        if ($branchAccess->isUnrestricted($user, $workspace->id)) {
            return;
        }

        $branchId = $data['branch_id'] ?? null;

        if ($branchId === null && isset($data['listing_id'])) {
            $branchId = PropertyListing::query()->withoutGlobalScope('workspace')->whereKey((int) $data['listing_id'])->value('branch_id');
        }

        if ($branchId === null && isset($data['client_profile_id'])) {
            $branchId = ClientProfile::query()->withoutGlobalScope('workspace')->whereKey((int) $data['client_profile_id'])->value('branch_id');
        }

        if ($branchId === null) {
            $branchId = Branch::query()
                ->withoutGlobalScope('workspace')
                ->where('workspace_id', $workspace->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->value('id');
        }

        abort_unless($branchAccess->canAccess($user, $branchId === null ? null : (int) $branchId, (int) $workspace->id), 404);
    }

    /**
     * Map the validated payload onto the lifecycle's data keys.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function lifecycleData(array $data): array
    {
        $resolve = function (?int $id, string $model): mixed {
            return $id !== null ? $model::query()->findOrFail($id) : null;
        };

        return [
            'clientProfile' => $resolve(isset($data['client_profile_id']) ? (int) $data['client_profile_id'] : null, ClientProfile::class),
            'listing' => $resolve(isset($data['listing_id']) ? (int) $data['listing_id'] : null, PropertyListing::class),
            'property' => $resolve(isset($data['property_id']) ? (int) $data['property_id'] : null, Property::class),
            'branch' => $resolve(isset($data['branch_id']) ? (int) $data['branch_id'] : null, Branch::class),
            'contactName' => $data['contact_name'] ?? null,
            'contactPhone' => $data['contact_phone'] ?? null,
            'contactEmail' => $data['contact_email'] ?? null,
            'source' => $data['source'] ?? null,
            'subject' => $data['subject'] ?? null,
            'message' => $data['message'] ?? null,
            'assignedTo' => $resolve(isset($data['assigned_to_user_id']) ? (int) $data['assigned_to_user_id'] : null, User::class),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ClientInquiry $row): array
    {
        return [
            'id' => $row->id,
            'inquiry_reference' => $row->inquiry_reference,
            'status' => $row->status->value,
            'source' => $row->source->value,
            'subject' => $row->subject,
            'contact_name' => $row->contact_name,
            'contact_phone' => $row->contact_phone,
            'contact_email' => $row->contact_email,
            'branch' => $row->branch->only(['id', 'name']),
            'listing' => $row->listing?->only(['id', 'listing_reference']),
            'assigned_to' => $row->assignedTo?->only(['id', 'first_name', 'last_name']),
            'created_at' => $row->created_at?->toISOString(),
            'updated_at' => $row->updated_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(ClientInquiry $inquiry): array
    {
        return [
            ...$this->row($inquiry),
            'property' => $inquiry->property?->only(['id', 'property_code', 'name']),
            'client_profile' => $inquiry->client_profile_id !== null ? ['id' => $inquiry->client_profile_id] : null,
            'message' => $inquiry->message,
            'status_history' => $inquiry->statusHistory()->chronological()->get()
                ->map(fn (InquiryStatusHistory $row): array => [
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
