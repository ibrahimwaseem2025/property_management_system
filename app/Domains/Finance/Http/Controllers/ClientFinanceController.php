<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Controllers;

use App\Domains\Finance\Enums\PaymentAllocationStatus;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Finance\Policies\PaymentPolicy;
use App\Domains\Finance\Policies\SecurityDepositPolicy;
use App\Domains\Leases\Models\Lease;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W4 — the CLIENT portal finance surface: identity-based `viewOwn` reads
 * ONLY (BR-77). The rows are resolved through the actor's workspace-
 * scoped client profile — never through BranchAccess, never through a
 * finance permission. Another client's row id is a 404.
 *
 * The payload keeps receipt fields only: no internal staff identity, no
 * branch internals. Paid/partial is derived from `rent_schedules.status`
 * — payments carry no `status` column.
 */
final class ClientFinanceController extends Controller
{
    private const PER_PAGE = 25;

    public function schedules(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $schedules = RentSchedule::query()
            ->with(['lease:id,lease_reference,client_profile_id'])
            ->whereIn('lease_id', $this->ownLeaseIds($user, $workspace))
            ->when($request->filled('status') && in_array($request->string('status')->toString(), ['pending', 'partial', 'settled', 'void'], true), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->orderBy('due_date')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Finance/Client/Index', [
            'schedules' => [
                'data' => collect($schedules->items())->map(fn (RentSchedule $row): array => $this->scheduleRow($row)),
                'current_page' => $schedules->currentPage(),
                'last_page' => $schedules->lastPage(),
                'total' => $schedules->total(),
                'per_page' => $schedules->perPage(),
            ],
            'filters' => [
                'status' => $request->string('status')->toString() ?: null,
            ],
        ]);
    }

    public function payments(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $payments = Payment::query()
            ->whereIn('client_profile_id', $this->ownClientProfileIds($user, $workspace))
            ->orderByDesc('payments.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        /** @var Collection<int, Payment> $items */
        $items = collect($payments->items());

        return Inertia::render('Finance/Client/Index', [
            'payments' => [
                'data' => $items->map(fn (Payment $row): array => $this->paymentRow($row)),
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'total' => $payments->total(),
                'per_page' => $payments->perPage(),
            ],
        ]);
    }

    public function paymentShow(Request $request, Payment $payment): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        // Identity-based read: another client's receipt is a 404.
        abort_unless((new PaymentPolicy)->viewOwn($user, $payment, $workspace), 404);

        return Inertia::render('Finance/Client/PaymentShow', [
            'payment' => $this->paymentRow($payment),
        ]);
    }

    public function deposit(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $deposit = SecurityDeposit::query()
            ->whereIn('lease_id', $this->ownLeaseIds($user, $workspace))
            ->orderByDesc('id')
            ->first();

        // The client has no active lease deposit yet — nothing to show.
        if ($deposit === null) {
            abort(404);
        }

        abort_unless((new SecurityDepositPolicy)->viewOwn($user, $deposit, $workspace), 404);

        $deposit->load(['lease:id,lease_reference']);
        $deposit->load(['transactions:id,security_deposit_id,type,amount,reason,occurred_at']);

        return Inertia::render('Finance/Client/Deposit', [
            'deposit' => [
                'id' => $deposit->id,
                'lease' => $deposit->lease->only(['id', 'lease_reference']),
                'currency_code' => $deposit->currency_code,
                'total_deposited' => $deposit->total_deposited,
                'total_deducted' => $deposit->total_deducted,
                'total_refunded' => $deposit->total_refunded,
                'balance' => $deposit->balance,
                'transactions' => $deposit->transactions->map(fn ($transaction): array => [
                    'id' => $transaction->id,
                    'type' => $transaction->type->value,
                    'amount' => $transaction->amount,
                    'reason' => $transaction->reason,
                    'occurred_at' => $transaction->occurred_at->toISOString(),
                ])->all(),
            ],
        ]);
    }

    /**
     * The client's OWN lease ids inside this workspace (identity path).
     *
     * @return list<int>
     */
    private function ownLeaseIds(User $user, Workspace $workspace): array
    {
        return Lease::query()
            ->whereIn('client_profile_id', $this->ownClientProfileIds($user, $workspace))
            ->pluck('id')
            ->all();
    }

    /**
     * @return list<int>
     */
    private function ownClientProfileIds(User $user, Workspace $workspace): array
    {
        return ClientProfile::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->pluck('id')
            ->all();
    }

    private function scheduleRow(RentSchedule $row): array
    {
        $allocated = (string) $row->allocations()
            ->where('status', PaymentAllocationStatus::Active->value)
            ->sum('amount');

        return [
            'id' => $row->id,
            'period_month' => $row->period_month->format('Y-m'),
            'due_date' => $row->due_date->toDateString(),
            'amount' => $row->amount,
            'charge_kind' => $row->charge_kind->value,
            'status' => $row->status->value,
            'lease' => $row->lease->only(['id', 'lease_reference']),
            'allocations_total' => $allocated,
            'outstanding_amount' => bcsub((string) $row->amount, $allocated, 2),
        ];
    }

    /**
     * The client's own receipt fields only — no recorded_by identity, no
     * branch internals, no status (payments have no status column).
     */
    private function paymentRow(Payment $row): array
    {
        return [
            'id' => $row->id,
            'receipt_number' => $row->receipt_number,
            'type' => $row->type->value,
            'amount' => $row->amount,
            'method' => $row->method->value,
            'paid_at' => $row->paid_at->toDateString(),
            'external_reference' => $row->external_reference,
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
