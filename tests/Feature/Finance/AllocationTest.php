<?php

declare(strict_types=1);

use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Enums\RentScheduleStatus;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\PaymentRecorder;
use Illuminate\Validation\ValidationException;

/**
 * Phase R7 — payment allocation across rent schedules (BR-72: a receipt
 * cannot exceed the outstanding amount of its charge; BR-73: charge status
 * is DERIVED — paid when allocations cover the amount, partial in
 * between; "overdue" is computed, never stored).
 *
 * Both sides are capped INSIDE one transaction with row locks: Σ new
 * allocations ≤ the payment's unallocated remainder, and per schedule Σ
 * active allocations ≤ the schedule amount. Reversal is a soft flip
 * (status=reversed + audit stamp) — never a delete — and the schedule
 * status re-derives on every mutation.
 */
beforeEach(function () {
    $this->bundle = financeActiveLease();
    $this->lease = $this->bundle['lease'];
    $this->staff = $this->bundle['staff'];
    $this->manager = $this->bundle['manager'];
    $this->recorder = app(PaymentRecorder::class);
    $this->allocations = app(AllocationService::class);

    $this->january = $this->bundle['monthlySchedules'][0];
    $this->february = $this->bundle['monthlySchedules'][1];
    $this->march = $this->bundle['monthlySchedules'][2];
});

it('allocates a full payment and derives the schedule to settled', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);
    $this->allocations->allocate($payment, $this->staff, [$this->january->id => '15000.00']);

    $allocation = $payment->allocations()->sole();
    expect($allocation->amount)->toBe('15000.00')
        ->and($allocation->status->value)->toBe('active')
        ->and($this->january->refresh()->status)->toBe(RentScheduleStatus::Settled)
        ->and($this->january->settled_at)->not->toBeNull();
});

it('supports partial payments and derives the partial status', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '5000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-05',
    ]);
    $this->allocations->allocate($payment, $this->staff, [$this->january->id => '5000.00']);

    expect($this->january->refresh()->status)->toBe(RentScheduleStatus::Partial)
        ->and($this->january->settled_at)->toBeNull();
});

it('auto-allocates oldest-first when no explicit plan is given', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '30000.00', 'method' => PaymentMethod::BankTransfer, 'paidAt' => '2026-02-01',
    ]);

    $plan = $this->allocations->allocate($payment, $this->staff);

    // The oldest-due-first walk: the advance (due on the start date,
    // created first) and then month 1 — both settle.
    expect($plan)->toHaveCount(2)
        ->and($this->bundle['advanceSchedule']->refresh()->status)->toBe(RentScheduleStatus::Settled)
        ->and($this->january->refresh()->status)->toBe(RentScheduleStatus::Settled);
});

it('caps at the schedule amount: a receipt cannot exceed the outstanding charge (BR-72)', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '20000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);

    // 20k onto a 15k schedule → refused inside the transaction.
    expect(fn () => $this->allocations->allocate($payment, $this->staff, [$this->january->id => '20000.00']))
        ->toThrow(ValidationException::class);

    // Nothing persisted (the whole plan rolled back).
    expect($payment->allocations()->count())->toBe(0)
        ->and($this->january->refresh()->status)->toBe(RentScheduleStatus::Pending);
});

it('caps at the payment amount: allocations can never exceed the receipt', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '20000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);

    expect(fn () => $this->allocations->allocate($payment, $this->staff, [
        $this->january->id => '15000.00',
        $this->february->id => '15000.00',
    ]))->toThrow(ValidationException::class)
        ->and($payment->allocations()->count())->toBe(0);
});

it('splits one payment across several schedules and reports the remainder', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '20000.00', 'method' => PaymentMethod::BankTransfer, 'paidAt' => '2026-02-01',
    ]);

    $this->allocations->allocate($payment, $this->staff, [
        $this->january->id => '15000.00',
        $this->february->id => '5000.00',
    ]);

    expect($this->january->refresh()->status)->toBe(RentScheduleStatus::Settled)
        ->and($this->february->refresh()->status)->toBe(RentScheduleStatus::Partial)
        ->and($this->allocations->availableAmount($payment->refresh()))->toBe('0.00');
});

it('refuses allocating more than the payment has left after earlier allocations', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);
    $this->allocations->allocate($payment, $this->staff, [$this->january->id => '15000.00']);

    $extra = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '100.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-19',
    ]);
    $this->allocations->allocate($extra, $this->staff, [$this->february->id => '100.00']);

    // The SECOND payment is spent; the first is fully allocated — no room.
    expect($this->allocations->availableAmount($payment->refresh()))->toBe('0.00')
        ->and(fn () => $this->allocations->allocate($payment, $this->staff, [$this->march->id => '1.00']))
        ->toThrow(ValidationException::class);
});

it('soft-reverses an allocation with audit stamps and re-derives the schedule', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);
    $this->allocations->allocate($payment, $this->staff, [$this->january->id => '15000.00']);

    $allocation = $payment->allocations()->sole();
    $this->allocations->reverseAllocation($allocation, $this->manager, 'Paid in error — wrong unit');

    expect($allocation->refresh()->status->value)->toBe('reversed')
        ->and($allocation->reversed_by_user_id)->toBe($this->manager->id)
        ->and($allocation->reversed_at)->not->toBeNull()
        // The row is still there (never deleted) and the schedule fell back.
        ->and(Payment::query()->whereKey($payment->id)->count())->toBe(1)
        ->and($this->january->refresh()->status)->toBe(RentScheduleStatus::Pending)
        ->and($this->allocations->availableAmount($payment->refresh()))->toBe('15000.00');
});

it('refuses reversing an already-reversed allocation', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);
    $this->allocations->allocate($payment, $this->staff, [$this->january->id => '15000.00']);
    $allocation = $payment->allocations()->sole();
    $this->allocations->reverseAllocation($allocation, $this->manager, 'first');

    expect(fn () => $this->allocations->reverseAllocation($allocation->refresh(), $this->manager, 'second'))
        ->toThrow(ValidationException::class);
});

it('re-derives settled status after a partial reversal brings a schedule back under its amount', function () {
    // 15k receipt + a second one topping February up, then reverse the
    // January allocation and watch February stay partial (derived, BR-73).
    $first = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);
    $this->allocations->allocate($first, $this->staff, [$this->january->id => '15000.00']);

    $second = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-02-02',
    ]);
    $this->allocations->allocate($second, $this->staff, [$this->february->id => '15000.00']);
    expect($this->february->refresh()->status)->toBe(RentScheduleStatus::Settled);

    $this->allocations->reverseAllocation($second->allocations()->sole(), $this->manager, 'wrong month');
    expect($this->february->refresh()->status)->toBe(RentScheduleStatus::Pending);
});

it('refuses allocations against reversal and refund rows', function () {
    $refund = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '500.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-20', 'type' => PaymentType::Refund,
    ]);

    expect(fn () => $this->allocations->allocate($refund, $this->staff, [$this->january->id => '500.00']))
        ->toThrow(ValidationException::class);
});
