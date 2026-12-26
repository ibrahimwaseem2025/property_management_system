<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Controllers;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Http\Requests\RecordDepositMovementRequest;
use App\Domains\Finance\Http\Requests\RefundDepositRequest;
use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Finance\Policies\SecurityDepositPolicy;
use App\Domains\Finance\Services\DepositService;
use App\Domains\Leases\Models\Lease;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W4 — the STAFF security-deposit surface over the dual-ledger liability
 * (BR-74): branch-scoped reads (through the lease's branch), movements
 * via DepositService::recordMovement, refunds via DepositService::refund.
 *
 * The refund is the four-eyes money-out: `approve payouts` (the policy
 * denies a Staff caller with 404) and the service re-checks permission,
 * caps at what was RECEIVED and writes BOTH ledgers atomically — its
 * ValidationException (permission/cap/reason) bubbles as 422.
 */
final class SecurityDepositController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view finance') || $user->can('manage deposits');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $visibleBranchIds = $branchAccess->branchIdsFor($user, $workspace->id);

        $deposits = SecurityDeposit::query()
            ->with(['lease:id,lease_reference,branch_id'])
            ->whereHas('lease', fn (Builder $q) => $this->scopeBranch($q, $visibleBranchIds, $request))
            ->when($request->filled('lease_id'), fn (Builder $q) => $q->where('lease_id', (int) $request->input('lease_id')))
            ->orderByDesc('security_deposits.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Finance/Deposits/Index', [
            'deposits' => [
                'data' => collect($deposits->items())->map(fn (SecurityDeposit $row): array => $this->row($row)),
                'current_page' => $deposits->currentPage(),
                'last_page' => $deposits->lastPage(),
                'total' => $deposits->total(),
                'per_page' => $deposits->perPage(),
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'filters' => [
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'lease_id' => $request->filled('lease_id') ? (int) $request->input('lease_id') : null,
            ],
        ]);
    }

    public function show(Request $request, SecurityDeposit $securityDeposit): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new SecurityDepositPolicy)->view($user, $securityDeposit, $workspace), 404);

        $securityDeposit->load(['lease:id,lease_reference']);
        $securityDeposit->load(['transactions:id,security_deposit_id,type,amount,reason,actor_id,reference,occurred_at']);

        return Inertia::render('Finance/Deposits/Show', [
            'deposit' => $this->detail($securityDeposit),
        ]);
    }

    /**
     * A deposit or deduction movement. A deduction without a reason and a
     * negative balance are refused by DepositService (422).
     */
    public function recordMovement(RecordDepositMovementRequest $request, SecurityDeposit $securityDeposit, DepositService $deposits): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new SecurityDepositPolicy)->manage($user, $securityDeposit, $workspace), 404);

        $type = DepositTransactionType::from($request->string('type')->toString());

        $transaction = $deposits->recordMovement(
            $securityDeposit,
            $user,
            $type,
            (string) $request->input('amount'),
            $request->filled('reason') ? $request->string('reason')->toString() : null,
            $request->filled('reference') ? $request->string('reference')->toString() : null,
        );

        $this->broadcastResourceChanged('finance', 'updated', $securityDeposit->id, $securityDeposit->workspace_id);

        return back()->with('success', __('finance.deposits.movement_recorded'));
    }

    /**
     * BR-74 — settle deposit money back to the tenant. The policy denies
     * callers without `approve payouts` (404); the service re-checks the
     * permission and caps at the amount actually received (422).
     */
    public function refund(RefundDepositRequest $request, SecurityDeposit $securityDeposit, DepositService $deposits): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new SecurityDepositPolicy)->approvePayout($user, $securityDeposit, $workspace), 404);

        $method = $request->filled('method')
            ? PaymentMethod::from($request->string('method')->toString())
            : PaymentMethod::BankTransfer;

        $deposits->refund(
            $securityDeposit,
            $user,
            (string) $request->input('amount'),
            (string) $request->input('reason'),
            $method,
        );

        $this->broadcastResourceChanged('finance', 'updated', $securityDeposit->id, $securityDeposit->workspace_id);

        return back()->with('success', __('finance.deposits.refunded'));
    }

    /**
     * @param  list<int>|null  $visibleBranchIds  null = unrestricted
     */
    private function scopeBranch(Builder $query, ?array $visibleBranchIds, Request $request): Builder
    {
        if ($visibleBranchIds === null) {
            return $query;
        }

        if ($request->filled('branch_id')) {
            $requested = (int) $request->input('branch_id');

            return $query->whereIn('leases.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));
        }

        return $query->whereIn('leases.branch_id', $visibleBranchIds);
    }

    private function row(SecurityDeposit $row): array
    {
        return [
            'id' => $row->id,
            'lease' => $row->lease->only(['id', 'lease_reference']),
            'currency_code' => $row->currency_code,
            'total_deposited' => $row->total_deposited,
            'total_deducted' => $row->total_deducted,
            'total_refunded' => $row->total_refunded,
            'balance' => $row->balance,
        ];
    }

    private function detail(SecurityDeposit $deposit): array
    {
        return [
            ...$this->row($deposit),
            'transactions' => $deposit->transactions->map(fn ($transaction): array => [
                'id' => $transaction->id,
                'type' => $transaction->type->value,
                'amount' => $transaction->amount,
                'reason' => $transaction->reason,
                'actor_id' => $transaction->actor_id,
                'reference' => $transaction->reference,
                'occurred_at' => $transaction->occurred_at->toISOString(),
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
