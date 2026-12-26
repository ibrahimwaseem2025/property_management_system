<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Controllers;

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Exceptions\InvalidLeaseTransition;
use App\Domains\Leases\Http\Requests\LeaseReasonRequest;
use App\Domains\Leases\Http\Requests\RenewLeaseRequest;
use App\Domains\Leases\Http\Requests\ReviseLeaseTermsRequest;
use App\Domains\Leases\Http\Requests\StoreLeaseRequest;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Models\LeaseStatusHistory;
use App\Domains\Leases\Policies\LeasePolicy;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W3 — the LEASE HTTP surface (docs/architecture/http-backend-plan/
 * 03-LEASES-HTTP.md): the branch-scoped staff reads (UD-01 via
 * BranchAccess), the ST-05 lifecycle transitions (draft from an approved
 * application, approve / revise / send / contract / activate / terminate /
 * cancel / renew) and the identity-based portal reads (viewOwn).
 *
 * Controllers stay thin: authorization in the policy (+ BranchAccess on the
 * staff paths), lifecycle rules in LeaseLifecycle (the ONLY status writer),
 * HTTP shaping here. InvalidLeaseTransition maps to a 422 — never a 500.
 */
final class LeaseController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view leases') || $user->can('manage leases');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $unrestricted = $branchAccess->isUnrestricted($user, $workspace->id);
        $visibleBranchIds = $unrestricted ? null : $branchAccess->branchIdsFor($user, $workspace->id);

        $status = LeaseStatus::tryFrom((string) $request->string('status'));

        $leases = Lease::query()
            ->with(['branch:id,name', 'unit:id,unit_code', 'property:id,property_code,name', 'ownerProfile:id', 'clientProfile:id'])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('leases.branch_id', $visibleBranchIds))
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status->value))
            ->when($request->filled('property_id'), fn (Builder $q) => $q->where('property_id', (int) $request->input('property_id')))
            ->when($request->filled('client_profile_id'), fn (Builder $q) => $q->where('client_profile_id', (int) $request->input('client_profile_id')))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('leases.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('leases.branch_id', $requested);
            })
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where('lease_reference', $op, $like);
            })
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Leases/Index', [
            'leases' => [
                'data' => collect($leases->items())->map(fn (Lease $row): array => $this->row($row)),
                'current_page' => $leases->currentPage(),
                'last_page' => $leases->lastPage(),
                'total' => $leases->total(),
                'per_page' => $leases->perPage(),
            ],
            'can_approve' => $user->can('approve leases'),
            'can_manage' => $user->can('manage leases'),
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'filters' => [
                'q' => $request->string('q')->toString() ?: null,
                'status' => $status?->value,
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'property_id' => $request->filled('property_id') ? (int) $request->input('property_id') : null,
                'client_profile_id' => $request->filled('client_profile_id') ? (int) $request->input('client_profile_id') : null,
            ],
        ]);
    }

    public function show(Request $request, Lease $lease): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertView($user, $workspace, $lease);

        $lease->load([
            'branch:id,name',
            'unit:id,unit_code',
            'property:id,property_code,name',
            'ownerProfile:id',
            'clientProfile:id',
            'application:id,application_reference',
            'executingStaff:id,first_name,last_name',
            'approver:id,first_name,last_name',
            'parties:id,lease_id,party_role,owner_profile_id,client_profile_id',
            'statusHistory',
            'documents',
            'signatures',
        ]);

        return Inertia::render('Leases/Show', [
            'lease' => $this->detail($lease),
            'documents' => $lease->documents->map(fn (LeaseDocument $document): array => $this->documentRow($document))->all(),
            'signatures' => $lease->signatures->map(fn (LeaseSignature $signature): array => $this->signatureRow($signature, includeTypedName: true))->all(),
            'can_approve' => $user->can('approve leases'),
            'can_manage' => $user->can('manage leases'),
        ]);
    }

    public function history(Request $request, Lease $lease): Response
    {
        $workspace = $this->currentTenant($request);
        $this->assertView($request->user(), $workspace, $lease);

        return Inertia::render('Leases/History', [
            'lease' => ['id' => $lease->id, 'lease_reference' => $lease->lease_reference],
            'history' => $lease->statusHistory()->orderBy('id')->get()->map(fn (LeaseStatusHistory $row): array => [
                'id' => $row->id,
                'old_status' => $row->old_status,
                'new_status' => $row->new_status,
                'changed_by_user_id' => $row->changed_by_user_id,
                'reason' => $row->reason,
                'created_at' => $row->created_at?->toISOString(),
            ])->all(),
        ]);
    }

    public function store(StoreLeaseRequest $request, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage leases'), 403);

        $data = $request->validated();
        $application = RentalApplication::query()->findOrFail((int) $data['application_id']);

        // The draft rides the APPLICATION's branch — a lease on a branch the
        // actor cannot reach is not disclosed (404 pattern).
        abort_unless(
            app(BranchAccess::class)->canAccess($user, $application->branch_id, $workspace->id),
            404,
        );

        try {
            $lease = $lifecycle->draftFromApplication($application, $user, $this->storeTerms($data));
        } catch (InvalidLeaseTransition $exception) {
            // BR-50 / BR-51 gates and the approved transition map are the
            // service's authority: a refusal is a business validation
            // failure, not a server error.
            throw ValidationException::withMessages([
                'status' => $exception->getMessage(),
            ]);
        }

        $this->broadcastResourceChanged('leases', 'created', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.drafted'));
    }

    public function approve(Request $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        // BR-52/BR-58: the `approve leases` permission + branch; the four-eyes
        // self-approval refusal arrives as a service ValidationException (422).
        abort_unless((new LeasePolicy)->approve($user, $lease, $workspace), 404);

        $this->runTransition(fn () => $lifecycle->approve($lease, $user), $lease);

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.approved'));
    }

    public function revise(ReviseLeaseTermsRequest $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new LeasePolicy)->manage($user, $lease, $workspace), 404);

        $data = $request->validated();
        $terms = [];

        if (isset($data['monthly_rent'])) {
            $terms['monthlyRent'] = $data['monthly_rent'];
        }
        if (isset($data['advance_amount'])) {
            $terms['advanceAmount'] = $data['advance_amount'];
        }
        if (isset($data['security_deposit_amount'])) {
            $terms['securityDepositAmount'] = $data['security_deposit_amount'];
        }
        if (isset($data['duration_months'])) {
            $terms['durationMonths'] = (int) $data['duration_months'];
        }
        if (isset($data['start_date'])) {
            $terms['startDate'] = $data['start_date'];
        }

        $this->runTransition(fn () => $lifecycle->reviseTerms($lease, $user, $terms), $lease);

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.revised'));
    }

    public function sendForSignatures(Request $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new LeasePolicy)->manage($user, $lease, $workspace), 404);

        $this->runTransition(fn () => $lifecycle->sendForSignatures($lease, $user), $lease);

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.sent_for_signatures'));
    }

    public function regenerateContract(Request $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new LeasePolicy)->manage($user, $lease, $workspace), 404);

        $this->runTransition(fn () => $lifecycle->generateContract($lease, $user), $lease);

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.contract_generated'));
    }

    public function activate(Request $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new LeasePolicy)->manage($user, $lease, $workspace), 404);

        $this->runTransition(fn () => $lifecycle->activate($lease, $user), $lease);

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.activated'));
    }

    public function terminate(LeaseReasonRequest $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        // BR-58: termination is manager authority — the `approve leases`
        // permission + branch.
        abort_unless((new LeasePolicy)->approve($user, $lease, $workspace), 404);

        $reason = (string) $request->validated()['reason'];

        $this->runTransition(fn () => $lifecycle->terminate($lease, $user, $reason), $lease);

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.terminated'));
    }

    public function cancel(LeaseReasonRequest $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new LeasePolicy)->manage($user, $lease, $workspace), 404);

        $reason = (string) $request->validated()['reason'];

        $this->runTransition(fn () => $lifecycle->cancel($lease, $user, $reason), $lease);

        $this->broadcastResourceChanged('leases', 'updated', $lease->id, $lease->workspace_id);

        return back()->with('success', __('leases.http.cancelled'));
    }

    public function renew(RenewLeaseRequest $request, Lease $lease, LeaseLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless((new LeasePolicy)->manage($user, $lease, $workspace), 404);

        $data = $request->validated();
        $terms = [];

        if (isset($data['start_date'])) {
            $terms['startDate'] = $data['start_date'];
        }
        if (isset($data['duration_months'])) {
            $terms['durationMonths'] = (int) $data['duration_months'];
        }
        if (isset($data['monthly_rent'])) {
            $terms['monthlyRent'] = $data['monthly_rent'];
        }
        if (isset($data['advance_amount'])) {
            $terms['advanceAmount'] = $data['advance_amount'];
        }
        if (isset($data['security_deposit_amount'])) {
            $terms['securityDepositAmount'] = $data['security_deposit_amount'];
        }
        if (isset($data['payment_frequency'])) {
            $terms['paymentFrequency'] = $data['payment_frequency'];
        }
        if (isset($data['council_registration_ref'])) {
            $terms['councilRegistrationRef'] = $data['council_registration_ref'];
        }

        try {
            $successor = $lifecycle->draftRenewal($lease, $user, $terms);
        } catch (InvalidLeaseTransition $exception) {
            throw ValidationException::withMessages([
                'status' => $exception->getMessage(),
            ]);
        }

        $this->broadcastResourceChanged('leases', 'created', $successor->id, $successor->workspace_id);

        return back()->with('success', __('leases.http.renewed'));
    }

    // ── Portal (identity-based viewOwn; NO BranchAccess on these paths) ─────

    public function clientIndex(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        [$ownerProfileIds, $clientProfileIds] = $this->ownProfileIds($user, $workspace->id);
        $isOwner = $ownerProfileIds->isNotEmpty() && $clientProfileIds->isEmpty();

        $leases = Lease::query()
            ->with(['branch:id,name', 'unit:id,unit_code', 'property:id,property_code,name', 'ownerProfile:id', 'clientProfile:id'])
            ->where(function (Builder $q) use ($ownerProfileIds, $clientProfileIds): void {
                $q->whereIn('owner_profile_id', $ownerProfileIds)
                    ->orWhereIn('client_profile_id', $clientProfileIds);
            })
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Leases/ClientIndex', [
            'leases' => [
                'data' => collect($leases->items())->map(fn (Lease $row): array => $this->clientRow($row, maskTenant: $isOwner))->all(),
                'current_page' => $leases->currentPage(),
                'last_page' => $leases->lastPage(),
                'total' => $leases->total(),
                'per_page' => $leases->perPage(),
            ],
        ]);
    }

    public function clientShow(Request $request, Lease $lease): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $policy = new LeasePolicy;
        // Identity-only: the actor's workspace-scoped owner/client profile
        // must be the lease's principal pair. A non-party is a 404.
        abort_unless($policy->viewOwn($user, $lease, $workspace), 404);

        [$ownerProfileIds, $clientProfileIds] = $this->ownProfileIds($user, $lease->workspace_id);
        $isOwner = $ownerProfileIds->isNotEmpty() && $clientProfileIds->isEmpty();
        $maskTenant = $isOwner;

        $lease->load([
            'branch:id,name',
            'unit:id,unit_code',
            'property:id,property_code,name',
            'ownerProfile:id',
            'clientProfile:id',
            'parties:id,lease_id,party_role,owner_profile_id,client_profile_id',
            'documents',
            'signatures',
        ]);

        return Inertia::render('Leases/ClientShow', [
            'lease' => $this->clientDetail($lease, maskTenant: $maskTenant),
            'documents' => $lease->documents->map(fn (LeaseDocument $document): array => $this->documentRow($document))->all(),
            'signatures' => $lease->signatures->map(fn (LeaseSignature $signature): array => $this->signatureRow(
                $signature,
                includeTypedName: (int) $signature->signer_user_id === (int) $user->id,
            ))->all(),
        ]);
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Map the validated snake_case payload onto LeaseLifecycle's camelCase
     * $terms keys (§D). Additional parties ride lease_parties as
     * {role, owner_profile_id?, client_profile_id?}.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function storeTerms(array $data): array
    {
        $terms = [
            'startDate' => $data['start_date'],
            'durationMonths' => (int) $data['duration_months'],
            'monthlyRent' => $data['monthly_rent'] ?? null,
            'advanceAmount' => $data['advance_amount'] ?? null,
            'securityDepositAmount' => $data['security_deposit_amount'] ?? null,
            'paymentFrequency' => $data['payment_frequency'] ?? null,
            'councilRegistrationRef' => $data['council_registration_ref'] ?? null,
            'parties' => [],
        ];

        foreach ((array) ($data['parties'] ?? []) as $party) {
            $terms['parties'][] = [
                'role' => $party['party_role'],
                'owner_profile_id' => $party['owner_profile_id'] ?? null,
                'client_profile_id' => $party['client_profile_id'] ?? null,
            ];
        }

        return $terms;
    }

    private function runTransition(callable $operation, Lease $lease): void
    {
        try {
            $operation();
        } catch (InvalidLeaseTransition $exception) {
            // The approved ST-05 map is authoritative: an illegal move (e.g.
            // activating an unsigned lease) is a business validation failure,
            // not a server error.
            throw ValidationException::withMessages([
                'status' => $exception->getMessage(),
            ]);
        }
    }

    private function assertView(User $user, Workspace $workspace, Lease $lease): void
    {
        $policy = new LeasePolicy;

        $staffAllowed = ($user->can('view leases') || $user->can('manage leases'))
            && $policy->view($user, $lease, $workspace);
        $isOwn = $policy->viewOwn($user, $lease, $workspace);
        abort_unless($staffAllowed || $isOwn, 404);
    }

    /**
     * The actor's workspace-scoped owner/client profile ids (identity-based
     * portal reads; mirrors LeasePolicy::viewOwn).
     *
     * @return array{0: Collection<int, int>, 1: Collection<int, int>}
     */
    private function ownProfileIds(User $user, int $workspaceId): array
    {
        $ownerProfileIds = OwnerProfile::query()
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $user->id)
            ->pluck('id');

        $clientProfileIds = ClientProfile::query()
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $user->id)
            ->pluck('id');

        return [$ownerProfileIds, $clientProfileIds];
    }

    /**
     * Staff LeaseRow (§F).
     */
    private function row(Lease $row): array
    {
        return [
            'id' => $row->id,
            'lease_reference' => $row->lease_reference,
            'status' => $row->status->value,
            'start_date' => $row->start_date->toDateString(),
            'end_date' => $row->end_date->toDateString(),
            'duration_months' => $row->duration_months,
            'monthly_rent' => $row->monthly_rent,
            'advance_amount' => $row->advance_amount,
            'security_deposit_amount' => $row->security_deposit_amount,
            'currency_code' => $row->currency_code,
            'payment_frequency' => $row->payment_frequency,
            'generated_at' => $row->generated_at?->toISOString(),
            'fully_signed_at' => $row->fully_signed_at?->toISOString(),
            'activated_at' => $row->activated_at?->toISOString(),
            'branch' => $row->branch->only(['id', 'name']),
            'property' => $row->property->only(['id', 'property_code', 'name']),
            'unit' => $row->unit->only(['id', 'unit_code']),
            'owner_profile' => $row->ownerProfile->only(['id']),
            'client_profile' => $row->clientProfile->only(['id']),
        ];
    }

    /**
     * Staff LeaseDetail (§F): the row plus the workflow facts. Staff-only
     * identifiers live here ONLY — the portal shapers never include them.
     */
    private function detail(Lease $lease): array
    {
        return [
            ...$this->row($lease),
            'application' => $lease->application?->only(['id', 'application_reference']),
            'executing_staff' => $lease->executingStaff->only(['id', 'first_name', 'last_name']),
            'approver' => $lease->approver?->only(['id', 'first_name', 'last_name']),
            // approved_at has no datetime cast on the model — normalize here.
            'approved_at' => $lease->approved_at !== null ? Carbon::parse($lease->approved_at)->toISOString() : null,
            'council_registration_ref' => $lease->council_registration_ref,
            'termination_reason' => $lease->termination_reason,
            'renewed_from_lease_id' => $lease->renewed_from_lease_id,
            'parties' => $lease->parties->map(fn ($party): array => [
                'id' => $party->id,
                'party_role' => $party->party_role->value,
                'owner_profile_id' => $party->owner_profile_id,
                'client_profile_id' => $party->client_profile_id,
            ])->all(),
            'status_history' => $lease->statusHistory->map(fn (LeaseStatusHistory $row): array => [
                'id' => $row->id,
                'old_status' => $row->old_status,
                'new_status' => $row->new_status,
                'changed_by_user_id' => $row->changed_by_user_id,
                'reason' => $row->reason,
                'created_at' => $row->created_at?->toISOString(),
            ])->all(),
        ];
    }

    private function documentRow(LeaseDocument $document): array
    {
        return [
            'id' => $document->id,
            'document_version' => $document->document_version,
            'document_type' => $document->document_type->value,
            'document_hash' => $document->document_hash,
            'is_final' => $document->is_final,
            'generated_at' => $document->generated_at?->toISOString(),
            'file_item_id' => $document->file_item_id,
        ];
    }

    private function signatureRow(LeaseSignature $signature, bool $includeTypedName): array
    {
        return [
            'id' => $signature->id,
            'lease_id' => $signature->lease_id,
            'lease_document_id' => $signature->lease_document_id,
            'signer_role' => $signature->signer_role,
            'status' => $signature->status->value,
            'signature_method' => $signature->signature_method?->value,
            'typed_name' => $includeTypedName ? $signature->typed_name : null,
            'signed_at' => $signature->signed_at?->toISOString(),
            'decline_reason' => $signature->decline_reason,
        ];
    }

    /**
     * Portal row (§F): the contract facts only. NEVER includes the staff
     * identifiers (executing_staff_user_id, approved_by_user_id) or the
     * staff/approver profiles.
     *
     * OPEN SHAPING RULE (flagged per the plan): before `fully_signed_at`, an
     * owner-facing payload OMITS the tenant identity (`client_profile`) —
     * "tenant anonymized until signed". No new fields are invented; the key
     * is simply withheld until the lease is fully signed. A client-facing
     * payload keeps both profile ids (ids only — no names).
     */
    private function clientRow(Lease $row, bool $maskTenant): array
    {
        $payload = [
            'id' => $row->id,
            'lease_reference' => $row->lease_reference,
            'status' => $row->status->value,
            'start_date' => $row->start_date->toDateString(),
            'end_date' => $row->end_date->toDateString(),
            'duration_months' => $row->duration_months,
            'monthly_rent' => $row->monthly_rent,
            'advance_amount' => $row->advance_amount,
            'security_deposit_amount' => $row->security_deposit_amount,
            'currency_code' => $row->currency_code,
            'payment_frequency' => $row->payment_frequency,
            'fully_signed_at' => $row->fully_signed_at?->toISOString(),
            'activated_at' => $row->activated_at?->toISOString(),
            'branch' => $row->branch->only(['id', 'name']),
            'property' => $row->property->only(['id', 'property_code', 'name']),
            'unit' => $row->unit->only(['id', 'unit_code']),
            'owner_profile' => $row->ownerProfile->only(['id']),
            'client_profile' => $row->clientProfile->only(['id']),
        ];

        if ($maskTenant && $row->fully_signed_at === null) {
            unset($payload['client_profile']);
        }

        return $payload;
    }

    /**
     * Portal detail: the row plus the parties. Still no staff identifiers.
     */
    private function clientDetail(Lease $lease, bool $maskTenant): array
    {
        return [
            ...$this->clientRow($lease, $maskTenant),
            'parties' => $lease->parties->map(fn ($party): array => [
                'id' => $party->id,
                'party_role' => $party->party_role->value,
                'owner_profile_id' => $party->owner_profile_id,
                'client_profile_id' => $party->client_profile_id,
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
