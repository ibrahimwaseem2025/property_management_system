<?php

declare(strict_types=1);

use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PayoutItemType;
use App\Domains\Finance\Enums\PayoutStatus;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Finance\Services\OwnerStatementPayload;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Property\Models\PropertyManagementAgreement;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Phase R7 — owner payouts (BR-75: payouts are monthly, per lease; BR-77:
 * owners see only their own earnings; AR-13: downloadable statement via
 * file_items; ADR-011: the owner-facing payload is anonymised server-side
 * — the ledger items carry NO tenant names).
 *
 * Header arithmetic is an invariant, not a hope: gross − fees = net AND
 * Σ items reconcile to the header on every write, asserted inside the
 * transaction. One live payout per (lease, period) — partial unique, so a
 * re-calc voids a CALCULATED-only payout and refuses approved/paid ones.
 */
beforeEach(function () {
    $this->bundle = financeActiveLease();
    $this->lease = $this->bundle['lease'];
    $this->property = $this->bundle['property'];
    $this->staff = $this->bundle['staff'];
    $this->manager = $this->bundle['manager'];
    $this->ownerUser = $this->bundle['listing']->ownerProfile->user;
    $this->payouts = app(PayoutCalculator::class);
    $this->recorder = app(PaymentRecorder::class);

    // Month 1 rent received in full (cash basis: paid in the month).
    $this->firstMonth = $this->bundle['monthlySchedules'][0];
    $this->feePeriod = $this->firstMonth->period_month->format('Y-m');
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::BankTransfer, 'paidAt' => $this->firstMonth->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate(
        $payment, $this->staff,
        [$this->firstMonth->id => '15000.00'],
    );

    // A 10% fee rule for the property.
    PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $this->bundle['workspace']->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);
    $this->fee = app(FeeCalculator::class)->calculate($this->lease, $this->feePeriod, $this->staff);
});

it('builds the payout arithmetic: gross − fee = net and items reconcile to the header', function () {
    $payment = Payment::query()->where('lease_id', $this->lease->id)->where('type', 'payment')->sole();
    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);

    $rentItems = $payout->items()->where('item_type', PayoutItemType::Rent->value)->get();
    $feeItems = $payout->items()->where('item_type', PayoutItemType::Fee->value)->get();

    expect($rentItems->sum('amount'))->toBe(15000.0)
        ->and($rentItems->sole()->payment_id)->toBe($payment->id)
        ->and($feeItems->sole()->amount)->toBe('1500.00')
        ->and((float) $payout->gross_rent)->toBe(15000.0)
        ->and((float) $payout->fees_total)->toBe(1500.0)
        ->and($payout->net_amount)->toBe('13500.00')
        ->and($payout->status)->toBe(PayoutStatus::Calculated)
        ->and($payout->calculated_by_user_id)->toBe($this->staff->id)
        ->and($payout->payout_reference)->toMatch('/^PYT-/');
});

it('groups one rent item per receipt and links the fee item to its fee row', function () {
    // Two receipts in the period (15000 + 5000 on a later schedule).
    $extra = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '5000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->firstMonth->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate(
        $extra, $this->staff,
        [$this->bundle['monthlySchedules'][1]->id => '5000.00'],
    );

    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);
    $rentItems = $payout->items()->where('item_type', PayoutItemType::Rent->value)->get();

    expect($rentItems)->toHaveCount(2)
        ->and((float) $payout->gross_rent)->toBe(20000.0)
        // Fee was snapshotted on the January receipts BEFORE the second one
        // existed — the fee item is what the fee row says.
        ->and((float) $payout->fees_total)->toBe(1500.0)
        ->and($payout->items()->where('item_type', PayoutItemType::Fee->value)->sole()->management_fee_id)->toBe($this->fee->id);
});

it('excludes reversed cash from the gross (net receipts, cash basis)', function () {
    $extra = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '5000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->firstMonth->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate(
        $extra, $this->staff,
        [$this->bundle['monthlySchedules'][1]->id => '5000.00'],
    );
    $this->recorder->reverse($extra, $this->manager, 'duplicate slip');

    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);

    expect((float) $payout->gross_rent)->toBe(15000.0);
});

it('refuses an empty period (nothing to pay the owner for)', function () {
    $emptyPeriod = $this->bundle['monthlySchedules'][4]->period_month->format('Y-m');

    expect(fn () => $this->payouts->calculate($this->lease, $emptyPeriod, $this->staff))
        ->toThrow(ValidationException::class);
});

it('re-calculates by voiding a calculated-only payout, refuses approved or paid', function () {
    $first = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);

    // Re-calc: the calculated-only row is voided, a fresh one appears.
    $second = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);
    expect($first->refresh()->status)->toBe(PayoutStatus::Void)
        ->and($second->exists)->toBeTrue();

    // Approved payouts are locked — the numbers back statements.
    $this->payouts->approve($second, $this->manager);
    expect(fn () => $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff))
        ->toThrow(ValidationException::class);
});

it('enforces one live payout per lease-period at the database level', function () {
    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);

    expect(fn () => OwnerPayout::query()->create([
        'workspace_id' => $this->lease->workspace_id,
        'branch_id' => $this->lease->branch_id,
        'owner_profile_id' => $this->lease->owner_profile_id,
        'lease_id' => $this->lease->id,
        'period_month' => $this->firstMonth->period_month->toDateString(),
        'gross_rent' => '15000.00',
        'fees_total' => '1500.00',
        'net_amount' => '13500.00',
        'status' => 'calculated',
        'calculated_by_user_id' => $this->staff->id,
    ]))->toThrow(QueryException::class);

    $payout->forceFill(['status' => PayoutStatus::Void])->save();
    expect(OwnerPayout::query()->create([
        'workspace_id' => $this->lease->workspace_id,
        'branch_id' => $this->lease->branch_id,
        'owner_profile_id' => $this->lease->owner_profile_id,
        'lease_id' => $this->lease->id,
        'period_month' => $this->firstMonth->period_month->toDateString(),
        'gross_rent' => '15000.00',
        'fees_total' => '1500.00',
        'net_amount' => '13500.00',
        'status' => 'calculated',
        'calculated_by_user_id' => $this->staff->id,
    ])->exists)->toBeTrue();
});

it('walks calculated → approved → paid with stamps and a status history', function () {
    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);

    $this->payouts->approve($payout, $this->manager);
    expect($payout->refresh()->status)->toBe(PayoutStatus::Approved)
        ->and($payout->approved_by_user_id)->toBe($this->manager->id)
        ->and($payout->approved_at)->not->toBeNull();

    $this->payouts->markPaid($payout, $this->manager, 'TRF-99110');
    expect($payout->refresh()->status)->toBe(PayoutStatus::Paid)
        ->and($payout->paid_at)->not->toBeNull()
        ->and($payout->payout_reference)->toContain('TRF-99110');

    $walk = $payout->statusHistory()->orderBy('id')->pluck('to_status')->all();
    expect($walk)->toBe(['calculated', 'approved', 'paid']);
});

it('refuses paying an unapproved payout and voiding a paid one', function () {
    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);

    expect(fn () => $this->payouts->markPaid($payout, $this->manager, 'X'))
        ->toThrow(ValidationException::class);

    $this->payouts->approve($payout, $this->manager);
    $this->payouts->markPaid($payout, $this->manager, 'X');
    expect(fn () => $this->payouts->void($payout, $this->manager, 'after the fact'))
        ->toThrow(ValidationException::class);
});

it('generates the statement PDF as a file_item on the payout (AR-13)', function () {
    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);

    $file = $this->payouts->generateStatement($payout, $this->staff);

    expect($payout->refresh()->statement_file_item_id)->toBe($file->id)
        ->and($file->owner_type)->toBe('owner_payout')
        ->and($file->owner_id)->toBe($payout->id);
});

it('anonymises the owner-facing payload: no tenant names in statement or ledger rows (ADR-011)', function () {
    $payout = $this->payouts->calculate($this->lease, $this->feePeriod, $this->staff);
    $this->payouts->approve($payout, $this->manager);
    $this->payouts->generateStatement($payout, $this->manager);

    $tenantName = $this->bundle['client']->user->fullName();
    expect($tenantName)->not->toBe('');

    $payload = OwnerStatementPayload::for($payout->refresh());

    $encoded = json_encode($payload);
    expect($encoded)->not->toContain($tenantName)
        ->and($encoded)->toContain('Tenant')
        // The statement HTML carries the same discipline.
        ->and($payout->statementFileItem->metadata['html'] ?? ($payload['statement']['html'] ?? ''))
        ->not->toContain($tenantName);
});
