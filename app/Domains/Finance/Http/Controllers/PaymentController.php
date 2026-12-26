<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Controllers;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Http\Requests\AllocatePaymentRequest;
use App\Domains\Finance\Http\Requests\RecordPaymentRequest;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Policies\PaymentPolicy;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Leases\Models\Lease;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W4 — the STAFF payment surface over the append-only cash ledger:
 * branch-scoped reads, recording on a lease via PaymentRecorder (the
 * ledger's ONLY writer — its BR-76 AuthorizationException stays a 403,
 * its ValidationException a 422), and allocation via AllocationService.
 *
 * There is NO reversal route here: the reversal permission decision is
 * OPEN (`04` §A gap 3) — PaymentRecorder::reverse stays service-only and
 * `can_reverse` is therefore always false in the detail payload.
 *
 * Payments carry no `status` column — the ledger rows expose `type`
 * (payment|reversal|refund); paid/partial/overdue is DERIVED from
 * `rent_schedules.status` in the schedule surfaces.
 */
final class PaymentController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view finance') || $user->can('record payments');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $visibleBranchIds = $branchAccess->branchIdsFor($user, $workspace->id);

        $payments = Payment::query()
            ->with(['branch:id,name', 'lease:id,lease_reference,branch_id', 'recordedBy:id,first_name,last_name'])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('payments.branch_id', $visibleBranchIds))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('payments.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('payments.branch_id', $requested);
            })
            ->when($request->filled('lease_id'), fn (Builder $q) => $q->where('payments.lease_id', (int) $request->input('lease_id')))
            ->when($request->filled('method') && in_array($request->string('method')->toString(), array_column(PaymentMethod::cases(), 'value'), true), fn (Builder $q) => $q->where('method', $request->string('method')->toString()))
            ->when($request->filled('type') && in_array($request->string('type')->toString(), array_column(PaymentType::cases(), 'value'), true), fn (Builder $q) => $q->where('type', $request->string('type')->toString()))
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('receipt_number', $op, $like)
                        ->orWhere('external_reference', $op, $like);
                });
            })
            ->orderByDesc('payments.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        /** @var Collection<int, Payment> $items */
        $items = collect($payments->items());

        return Inertia::render('Finance/Payments/Index', [
            'payments' => [
                'data' => $items->map(fn (Payment $row): array => $this->row($row)),
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'total' => $payments->total(),
                'per_page' => $payments->perPage(),
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'filters' => [
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'lease_id' => $request->filled('lease_id') ? (int) $request->input('lease_id') : null,
                'method' => $request->string('method')->toString() ?: null,
                'type' => $request->string('type')->toString() ?: null,
                'q' => $request->string('q')->toString() ?: null,
            ],
        ]);
    }

    public function show(Request $request, Payment $payment): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new PaymentPolicy)->view($user, $payment, $workspace), 404);

        $payment->load(['branch:id,name', 'lease:id,lease_reference', 'recordedBy:id,first_name,last_name']);
        $payment->load(['reversals:id,parent_payment_id,receipt_number,amount,notes,created_at']);
        $payment->load(['allocations:id,payment_id,rent_schedule_id,amount,status,reversed_at,reversed_by_user_id']);

        return Inertia::render('Finance/Payments/Show', [
            'payment' => $this->detail($payment),
            'allocations' => $payment->allocations->map(fn ($allocation): array => [
                'id' => $allocation->id,
                'rent_schedule_id' => $allocation->rent_schedule_id,
                'amount' => $allocation->amount,
                'status' => $allocation->status->value,
                'reversed_at' => $allocation->reversed_at?->toISOString(),
                'reversed_by_user_id' => $allocation->reversed_by_user_id,
            ])->all(),
            'can_allocate' => $user->can('manage allocations'),
            // The reversal route is intentionally absent — the permission
            // decision is OPEN (`04` §A gap 3); nothing may claim it yet.
            'can_reverse' => false,
        ]);
    }

    /**
     * Record a receipt on a lease. Authorization: `record payments`
     * (policy), then the BR-76 branch match INSIDE PaymentRecorder — its
     * AuthorizationException bubbles as 403, never caught into 422.
     */
    public function store(RecordPaymentRequest $request, Lease $lease, PaymentRecorder $recorder): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new PaymentPolicy)->record($user, $workspace), 404);

        $payment = $recorder->record($lease, $user, $request->serviceData());

        $this->broadcastResourceChanged('finance', 'created', $payment->id, $payment->workspace_id);

        return back()->with('success', __('finance.payments.recorded'));
    }

    /**
     * Allocate a receipt across rent schedules (empty plan = auto
     * oldest-due-first). The two-sided caps live in AllocationService —
     * a refused plan is a 422.
     */
    public function allocate(AllocatePaymentRequest $request, Payment $payment, AllocationService $allocations): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new PaymentPolicy)->view($user, $payment, $workspace), 404);
        abort_unless($user->can('manage allocations'), 404);

        $allocations->allocate($payment, $user, $request->plan());

        $this->broadcastResourceChanged('finance', 'updated', $payment->id, $payment->workspace_id);

        return back()->with('success', __('finance.payments.allocated'));
    }

    private function row(Payment $row): array
    {
        return [
            'id' => $row->id,
            'receipt_number' => $row->receipt_number,
            'type' => $row->type->value,
            'amount' => $row->amount,
            'method' => $row->method->value,
            'paid_at' => $row->paid_at->toDateString(),
            'external_reference' => $row->external_reference,
            'notes' => $row->notes,
            'branch' => $row->branch->only(['id', 'name']),
            'lease' => $row->lease->only(['id', 'lease_reference']),
            'client_profile' => ['id' => $row->client_profile_id],
            'recorded_by' => $row->recordedBy->only(['id', 'first_name', 'last_name']),
            'proof_file_item_id' => $row->proof_file_item_id,
        ];
    }

    private function detail(Payment $payment): array
    {
        return [
            ...$this->row($payment),
            'parent_payment_id' => $payment->parent_payment_id,
            'reversals' => $payment->reversals->map(fn (Payment $reversal): array => [
                'id' => $reversal->id,
                'receipt_number' => $reversal->receipt_number,
                'amount' => $reversal->amount,
                'notes' => $reversal->notes,
                'created_at' => $reversal->created_at?->toISOString(),
            ])->all(),
            'allocations' => $payment->allocations->map(fn ($allocation): array => [
                'id' => $allocation->id,
                'rent_schedule_id' => $allocation->rent_schedule_id,
                'amount' => $allocation->amount,
                'status' => $allocation->status->value,
                'reversed_at' => $allocation->reversed_at?->toISOString(),
                'reversed_by_user_id' => $allocation->reversed_by_user_id,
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
