<?php

declare(strict_types=1);

use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Services\DepositService;
use Illuminate\Validation\ValidationException;

/**
 * Phase R7 — the security-deposit ledger (BR-74: the deposit is a
 * LIABILITY to the tenant, not income; refunds require Branch Manager
 * approval and cannot exceed what was received; §17.5.6 deduction
 * discipline: a deduction carries a mandatory reason and the acting user,
 * the balance never goes negative, and the cached totals always equal Σ
 * movements — asserted inside the writing transaction).
 *
 * The container row is R6's activation seam: activate() creates one
 * security_deposits row per lease; movements are R7's exclusive write.
 */
beforeEach(function () {
    $this->bundle = financeActiveLease();
    $this->lease = $this->bundle['lease'];
    $this->staff = $this->bundle['staff'];
    $this->manager = $this->bundle['manager'];
    $this->deposits = app(DepositService::class);
    $this->deposit = $this->lease->securityDeposit()->sole();
});

it('creates one container per lease at activation, zeroed and in the lease currency', function () {
    expect($this->deposit->currency_code)->toBe('MVR')
        ->and($this->deposit->total_deposited)->toBe('0.00')
        ->and($this->deposit->total_deducted)->toBe('0.00')
        ->and($this->deposit->total_refunded)->toBe('0.00')
        ->and($this->deposit->balance)->toBe('0.00')
        ->and($this->lease->securityDeposit()->count())->toBe(1);
});

it('records a deposit movement and keeps the cached totals equal to Σ movements', function () {
    $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deposit, '15000.00', null, 'Bank slip #8812');

    expect($this->deposit->refresh()->total_deposited)->toBe('15000.00')
        ->and($this->deposit->balance)->toBe('15000.00')
        ->and((float) $this->deposit->transactions()->where('type', DepositTransactionType::Deposit->value)->sum('amount'))->toBe(15000.0);
});

it('requires a reason and actor for deductions (§17.5.6)', function () {
    $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deposit, '15000.00', null, null);

    expect(fn () => $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deduction, '2000.00', null, null))
        ->toThrow(ValidationException::class)
        // An empty reason is no reason.
        ->and(fn () => $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deduction, '2000.00', '   ', null))
        ->toThrow(ValidationException::class);

    $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deduction, '2000.00', 'Unpaid damages — broken window', 'WS-202');
    expect($this->deposit->refresh()->total_deducted)->toBe('2000.00')
        ->and($this->deposit->balance)->toBe('13000.00');
});

it('prevents the balance from going negative', function () {
    $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deposit, '5000.00', null, null);

    expect(fn () => $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deduction, '6000.00', 'over', null))
        ->toThrow(ValidationException::class)
        ->and($this->deposit->refresh()->balance)->toBe('5000.00');
});

it('gates refunds behind the approve-payouts permission (BR-74 Branch Manager approval)', function () {
    $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deposit, '15000.00', null, null);

    // Staff (no approve-payouts) is refused...
    expect(fn () => $this->deposits->refund($this->deposit, $this->staff, '5000.00', 'Early move-out settlement'))
        ->toThrow(ValidationException::class);

    // ...the manager (Branch Manager role carries approve payouts) is not.
    $this->deposits->refund($this->deposit, $this->manager, '5000.00', 'Early move-out settlement');

    expect($this->deposit->refresh()->total_refunded)->toBe('5000.00')
        ->and($this->deposit->balance)->toBe('10000.00');
});

it('caps refunds at what was actually received (BR-74)', function () {
    $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deposit, '5000.00', null, null);

    // Refunding 6000 of a 5000 deposit — refused even though the balance
    // rule alone would allow it after deductions.
    expect(fn () => $this->deposits->refund($this->deposit, $this->manager, '6000.00', 'x'))
        ->toThrow(ValidationException::class);
});

it('keeps the cash ledger and the deposit ledger in step (refund writes both rows)', function () {
    $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deposit, '10000.00', null, null);

    $this->deposits->refund($this->deposit, $this->manager, '4000.00', 'Tenant overpaid deposit');

    $payment = Payment::query()
        ->where('lease_id', $this->lease->id)
        ->where('type', PaymentType::Refund->value)
        ->sole();

    expect($payment->amount)->toBe('4000.00')
        ->and($this->deposit->transactions()->where('type', DepositTransactionType::Refund->value)->sole()->reference)->toBe($payment->receipt_number);
});

it('asserts cached totals against movements inside the writing transaction', function () {
    // Tamper with the cache directly (bypassing the service) — the next
    // service write must detect the drift and refuse rather than bake it in.
    $this->deposit->forceFill(['total_deposited' => '999.99'])->save();

    expect(fn () => $this->deposits->recordMovement($this->deposit, $this->manager, DepositTransactionType::Deposit, '100.00', null, null))
        ->toThrow(ValidationException::class);
});
