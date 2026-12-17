<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Models\DepositTransaction;
use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Leases\Models\Lease;
use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DepositService — the exclusive writer of the deposit liability ledger
 * (BR-74, §17.5.6):
 *
 *  - the container row is created at activation (ensureForLease — R6's
 *    seam; first-write-wins, so re-activation is harmless);
 *  - a deduction REQUIRES a reason and the actor (the DB CHECK is the
 *    backstop), and can never push the balance negative;
 *  - a refund requires the `approve payouts` permission (Branch Manager
 *    gate, BR-74), can never exceed what was actually RECEIVED, and
 *    writes BOTH ledgers atomically: the liability movement plus the
 *    cash-side refund receipt, cross-referenced by receipt number;
 *  - every write re-syncs the cached totals and ASSERTS they equal Σ
 *    movements inside the transaction — a tampered cache refuses the
 *    write instead of baking the drift in.
 */
class DepositService
{
    public function __construct(
        private readonly PaymentRecorder $recorder,
    ) {}

    /**
     * The activation seam: one zeroed container per lease (currency
     * snapshotted from the lease). Idempotent.
     */
    public function ensureForLease(Lease $lease): SecurityDeposit
    {
        $existing = SecurityDeposit::query()
            ->withoutGlobalScope('workspace')
            ->where('workspace_id', $lease->workspace_id)
            ->where('lease_id', $lease->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return SecurityDeposit::query()->create([
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'currency_code' => $lease->currency_code,
            'total_deposited' => '0.00',
            'total_deducted' => '0.00',
            'total_refunded' => '0.00',
            'balance' => '0.00',
        ]);
    }

    /**
     * Record a deposit or deduction movement and re-sync the cached
     * totals. The whole write is one transaction.
     *
     * @throws ValidationException missing deduction reason, a negative
     *                             balance, or drifted cached totals
     */
    public function recordMovement(
        SecurityDeposit $deposit,
        User $actor,
        DepositTransactionType $type,
        string $amount,
        ?string $reason = null,
        ?string $reference = null,
    ): DepositTransaction {
        if ((float) $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A deposit movement must be greater than zero.']);
        }

        if ($type === DepositTransactionType::Deduction && ($reason === null || trim($reason) === '')) {
            throw ValidationException::withMessages(['reason' => 'A deduction requires a reason (§17.5.6).']);
        }

        return DB::transaction(function () use ($deposit, $actor, $type, $amount, $reason, $reference): DepositTransaction {
            /** @var SecurityDeposit $deposit */
            $deposit = SecurityDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();

            $this->assertTotalsMatchMovements($deposit);

            $nextBalance = bcadd((string) $deposit->balance, (string) match ($type) {
                DepositTransactionType::Deposit => $amount,
                DepositTransactionType::Deduction, DepositTransactionType::Refund => bcmul($amount, '-1', 2),
            }, 2);

            if (bccomp($nextBalance, '0', 2) < 0) {
                throw ValidationException::withMessages(['amount' => 'The deposit balance cannot go negative.']);
            }

            $transaction = DepositTransaction::query()->create([
                'workspace_id' => $deposit->workspace_id,
                'security_deposit_id' => $deposit->id,
                'type' => $type,
                'amount' => $amount,
                'reason' => $reason !== null && trim($reason) !== '' ? $reason : null,
                'actor_id' => $actor->id,
                'reference' => $reference,
                'occurred_at' => now(),
            ]);

            $this->syncTotals($deposit, $nextBalance);

            return $transaction;
        });
    }

    /**
     * BR-74 — settle deposit money back to the tenant: Branch Manager
     * approval (`approve payouts`), capped at what was RECEIVED (not the
     * balance — a deposit already partially deducted cannot be refunded
     * beyond what came in), writing the liability movement and the
     * cash-side refund receipt atomically.
     *
     * @throws ValidationException missing permission, cap exceeded, or
     *                             a missing reason
     */
    public function refund(
        SecurityDeposit $deposit,
        User $approver,
        string $amount,
        string $reason,
        PaymentMethod $method = PaymentMethod::BankTransfer,
    ): DepositTransaction {
        if (! $approver->hasPermissionTo('approve payouts')) {
            throw ValidationException::withMessages(['approval' => 'Refunding a deposit requires Branch Manager approval (BR-74).']);
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A refund requires a reason.']);
        }

        if ((float) $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A refund must be greater than zero.']);
        }

        return DB::transaction(function () use ($deposit, $approver, $amount, $reason, $method): DepositTransaction {
            /** @var SecurityDeposit $deposit */
            $deposit = SecurityDeposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();

            $this->assertTotalsMatchMovements($deposit);

            if (bccomp($amount, (string) $deposit->total_deposited, 2) > 0) {
                throw ValidationException::withMessages([
                    'amount' => 'A refund cannot exceed the deposit actually received (BR-74).',
                ]);
            }

            $nextBalance = bcsub((string) $deposit->balance, $amount, 2);
            if (bccomp($nextBalance, '0', 2) < 0) {
                throw ValidationException::withMessages(['amount' => 'The deposit balance cannot go negative.']);
            }

            // The cash side: a refund receipt in the append-only ledger.
            $refund = $this->recorder->record($deposit->lease, $approver, [
                'amount' => $amount,
                'method' => $method,
                'paidAt' => now()->toDateString(),
                'type' => PaymentType::Refund,
                'notes' => 'Deposit refund — '.$reason,
            ]);

            $transaction = DepositTransaction::query()->create([
                'workspace_id' => $deposit->workspace_id,
                'security_deposit_id' => $deposit->id,
                'type' => DepositTransactionType::Refund,
                'amount' => $amount,
                'reason' => $reason,
                'actor_id' => $approver->id,
                'reference' => $refund->receipt_number,
                'occurred_at' => now(),
            ]);

            $this->syncTotals($deposit, $nextBalance);

            return $transaction;
        });
    }

    /**
     * The cached totals MUST equal Σ movements — asserted inside the
     * writing transaction so a drifted cache refuses further writes
     * instead of baking the drift in.
     *
     * @throws ValidationException the cache drifted
     */
    private function assertTotalsMatchMovements(SecurityDeposit $deposit): void
    {
        $movement = static fn (DepositTransactionType $type): string => (string) $deposit->transactions()
            ->where('type', $type->value)
            ->sum('amount');

        $expected = [
            'total_deposited' => $movement(DepositTransactionType::Deposit),
            'total_deducted' => $movement(DepositTransactionType::Deduction),
            'total_refunded' => $movement(DepositTransactionType::Refund),
        ];

        foreach ($expected as $column => $sum) {
            if (bccomp((string) $deposit->{$column}, $sum, 2) !== 0) {
                throw ValidationException::withMessages([
                    $column => 'The cached deposit totals drifted from the movement ledger — refusing to write until reconciled.',
                ]);
            }
        }
    }

    /**
     * Persist the re-synced totals (the movement row already exists — the
     * sums are now the new truth).
     */
    private function syncTotals(SecurityDeposit $deposit, string $nextBalance): void
    {
        $deposit->forceFill([
            'total_deposited' => $deposit->transactions()->where('type', DepositTransactionType::Deposit->value)->sum('amount'),
            'total_deducted' => $deposit->transactions()->where('type', DepositTransactionType::Deduction->value)->sum('amount'),
            'total_refunded' => $deposit->transactions()->where('type', DepositTransactionType::Refund->value)->sum('amount'),
            'balance' => $nextBalance,
        ])->save();
    }
}
