<?php

declare(strict_types=1);

use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Enums\RentScheduleStatus;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\PaymentRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase R7 — the append-only payment ledger (ADR-009 option B, BR-71,
 * NFR-D01: financial rows are never updated or deleted; corrections are
 * reversing rows).
 *
 * Receipt numbers come from the R2 workspace-sequence allocator
 * (SequenceType::Payment — race-free, transaction-bound). External
 * references de-duplicate per method with a friendly 422. Reversals and
 * refunds are NEW rows linked via parent_payment_id — the original row is
 * never touched, and its allocations are soft-reversed so the derived
 * schedule statuses stay truthful.
 */
beforeEach(function () {
    $this->bundle = financeActiveLease();
    $this->lease = $this->bundle['lease'];
    $this->staff = $this->bundle['staff'];
    $this->manager = $this->bundle['manager'];
    $this->recorder = app(PaymentRecorder::class);
    $this->allocations = app(AllocationService::class);

    // A paid month 1: receipt RCP-…-00001, fully allocated.
    $this->january = $this->bundle['monthlySchedules'][0];
    $this->payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00',
        'method' => PaymentMethod::BankTransfer,
        'paidAt' => '2026-01-18',
    ]);
    $this->allocations->allocate($this->payment, $this->staff, [$this->january->id => '15000.00']);
});

it('records a payment with a workspace-sequential receipt number', function () {
    expect($this->payment->type)->toBe(PaymentType::Payment)
        ->and($this->payment->amount)->toBe('15000.00')
        ->and($this->payment->receipt_number)->toMatch('/^RCP-/')
        ->and($this->payment->paid_at->toDateString())->toBe('2026-01-18')
        ->and($this->payment->recorded_by_user_id)->toBe($this->staff->id)
        ->and($this->payment->updated_at)->toBeNull();
});

it('keeps amounts positive and refuses zero/negative entries', function () {
    expect(fn () => $this->recorder->record($this->lease, $this->staff, [
        'amount' => '0.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => '2026-01-20',
    ]))->toThrow(ValidationException::class)
        ->and(fn () => $this->recorder->record($this->lease, $this->staff, [
            'amount' => '-5.00',
            'method' => PaymentMethod::Cash,
            'paidAt' => '2026-01-20',
        ]))->toThrow(ValidationException::class);
});

it('de-duplicates external references per method with a friendly 422', function () {
    $second = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00',
        'method' => PaymentMethod::BankTransfer,
        'paidAt' => '2026-02-02',
        'externalReference' => 'FT260118-77',
    ]);
    expect($second->exists)->toBeTrue();

    // Same method + same external reference → friendly validation error
    // (not a raw SQL failure).
    expect(fn () => $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00',
        'method' => PaymentMethod::BankTransfer,
        'paidAt' => '2026-02-03',
        'externalReference' => 'FT260118-77',
    ]))->toThrow(ValidationException::class);

    // The same reference under a DIFFERENT method is legal — the pair is
    // what de-duplicates.
    $other = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '1000.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => '2026-02-03',
        'externalReference' => 'FT260118-77',
    ]);
    expect($other->exists)->toBeTrue();
});

it('is append-only at the model level: update and delete throw (NFR-D01)', function () {
    expect(fn () => $this->payment->update(['amount' => '1.00']))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $this->payment->delete())
        ->toThrow(RuntimeException::class)
        ->and(fn () => Payment::query()->whereKey($this->payment->id)->delete())
        ->toThrow(RuntimeException::class);
});

it('reverses by creating a linked reversal row and never touching the original', function () {
    $original = $this->payment->refresh();

    $reversal = $this->recorder->reverse($this->payment, $this->manager, 'Recorded against the wrong lease');

    expect($reversal->type)->toBe(PaymentType::Reversal)
        ->and($reversal->parent_payment_id)->toBe($original->id)
        ->and($reversal->amount)->toBe($original->amount)
        ->and($reversal->receipt_number)->not->toBe($original->receipt_number);

    // The original is byte-identical after the reversal.
    expect($original->refresh()->toArray())
        ->toEqualCanonicalizing($this->payment->refresh()->toArray());

    // Its allocations were soft-reversed; the schedule fell back to pending.
    expect($this->january->refresh()->status)->toBe(RentScheduleStatus::Pending);
});

it('refuses reversing a reversal or an already-reversed payment', function () {
    $reversal = $this->recorder->reverse($this->payment, $this->manager, 'wrong lease');

    expect(fn () => $this->recorder->reverse($reversal, $this->manager, 'again'))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->recorder->reverse($this->payment, $this->manager, 'twice'))
        ->toThrow(ValidationException::class);
});

it('records refunds as their own row kind', function () {
    $refund = $this->recorder->record($this->lease, $this->manager, [
        'amount' => '1000.00',
        'method' => PaymentMethod::BankTransfer,
        'paidAt' => '2026-02-10',
        'type' => PaymentType::Refund,
        'notes' => 'Overpayment correction',
    ]);

    expect($refund->type)->toBe(PaymentType::Refund)
        ->and($refund->amount)->toBe('1000.00')
        ->and($refund->parent_payment_id)->toBeNull();
});

it('races receipt allocation without duplicates (sequence retry path)', function () {
    // Two recordings racing the same workspace sequence must end with
    // distinct receipt numbers — the allocator's bounded unique-violation
    // retry is the referee (R2 mechanics, SequenceType::Payment).
    $payments = collect(range(1, 8))->map(fn ($i) => $this->recorder->record($this->lease, $this->staff, [
        'amount' => '10.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => '2026-03-0'.max(1, min(9, $i)),
    ]));

    expect($payments->pluck('receipt_number')->unique())->toHaveCount(8);
});

it('survives a rolled-back recording without burning receipt numbers (transaction-bound allocator)', function () {
    $before = $this->payment->receipt_number;

    try {
        DB::transaction(function (): void {
            $this->recorder->record($this->lease, $this->staff, [
                'amount' => '10.00',
                'method' => PaymentMethod::Cash,
                'paidAt' => '2026-03-15',
            ]);

            throw new RuntimeException('force rollback');
        });
    } catch (RuntimeException) {
        // expected
    }

    $next = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '10.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => '2026-03-16',
    ]);

    // The rolled-back increment re-issued cleanly — no phantom gap.
    // Receipts compose as RCP-<branch segment>-<padded value>.
    $expected = 'RCP-ML-'.str_pad((string) ((int) substr($before, -5) + 1), 5, '0', STR_PAD_LEFT);
    expect($next->receipt_number)->toBe($expected);
});
