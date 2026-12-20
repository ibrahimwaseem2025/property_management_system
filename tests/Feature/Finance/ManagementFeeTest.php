expect($fee->computed_amount)->toBe('1500.00')   // 10% of 15000 received
        ->and($fee->rate_type)->toBe(AgreementFeeType::Percentage)
        ->and((float) $fee->rate_snapshot)->toBe(10.0)
        ->and($fee->fixed_amount_snapshot)->toBeNull()
        ->and($fee->status->value)->toBe('active')
        ->and($fee->period_month->toDateString())->toBe($this->firstMonth->period_month->toDateString())
        ->and($fee->property_management_agreement_id)->not->toBeNull();
});

it('computes a fixed monthly fee from the agreement', function () {
    PropertyManagementAgreement::factory()->active()->fixedFee(2000)->createOne([
        'workspace_id' => $this->bundle['workspace']->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);

    $fee = $this->fees->calculate($this->lease, $this->feePeriod, $this->staff);

    expect($fee->computed_amount)->toBe('2000.00')
        ->and($fee->rate_type)->toBe(AgreementFeeType::FixedAmount)
        ->and((float) $fee->fixed_amount_snapshot)->toBe(2000.0)
        ->and($fee->rate_snapshot)->toBeNull();
});

it('bases the percentage on NET cash received — reversals reduce the base', function () {
    PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $this->bundle['workspace']->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);

    // A second receipt of 5000 in the month, then reversed.
    $extra = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '5000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->firstMonth->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate($extra, $this->staff, [$this->bundle['monthlySchedules'][1]->id => '5000.00']);
    app(PaymentRecorder::class)->reverse($extra, $this->manager, 'duplicate slip');

    $fee = $this->fees->calculate($this->lease, $this->feePeriod, $this->staff);

    // Net cash in the period = 15000 (the reversal cancels the extra 5000).
    expect($fee->computed_amount)->toBe('1500.00');
});

it('fails LOUDLY without an active fee-authoritative agreement (no universal fallback)', function () {
    expect(fn () => $this->fees->calculate($this->lease, $this->feePeriod, $this->staff))
        ->toThrow(ValidationException::class);

    // An agreement without a fee rule is equally unusable (U5) — the
    // factory defaults carry a rule, so strip it explicitly.
    PropertyManagementAgreement::factory()->active()->createOne([
        'workspace_id' => $this->bundle['workspace']->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->bundle['listing']->owner_profile_id,
        'fee_type' => null,
        'fee_value' => null,
    ]);

    expect(fn () => $this->fees->calculate($this->lease, $this->feePeriod, $this->staff))
        ->toThrow(ValidationException::class);
});

it('refuses a duplicate active fee and walks the void+recompute path instead', function () {
    PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $this->bundle['workspace']->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);

    $first = $this->fees->calculate($this->lease, $this->feePeriod, $this->staff);

    expect(fn () => $this->fees->calculate($this->lease, $this->feePeriod, $this->staff))
        ->toThrow(ValidationException::class);

    // Void + recompute: the rate moved to 12%.
    $this->fees->voidFee($first, $this->manager, 'Agreement rate corrected');
    $second = $this->fees->recalculate($this->lease, $this->feePeriod, $this->staff);

    expect($first->refresh()->status->value)->toBe('void')
        ->and($first->voided_at)->not->toBeNull()
        ->and($second->status->value)->toBe('active')
        ->and((float) $second->rate_snapshot)->toBe(10.0);
});

it('enforces one ACTIVE fee per lease-period at the database level (partial unique)', function () {
    PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $this->bundle['workspace']->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);
    $fee = $this->fees->calculate($this->lease, $this->feePeriod, $this->staff);

    expect(CatalogInspection::probeViolation(fn () => ManagementFee::query()->create([
        'workspace_id' => $this->lease->workspace_id,
        'lease_id' => $this->lease->id,
        'period_month' => $this->firstMonth->period_month->toDateString(),
        'rate_type' => 'percentage',
        'rate_snapshot' => 15,
        'computed_amount' => '2250.00',
        'status' => 'active',
        'calculated_by_user_id' => $this->staff->id,
    ])))->toBeInstanceOf(QueryException::class);

    // Two VOIDED rows for the period are history, not conflict.
    $fee->forceFill(['status' => 'void', 'voided_at' => now()])->save();
    ManagementFee::query()->create([
        'workspace_id' => $this->lease->workspace_id,
        'lease_id' => $this->lease->id,
        'period_month' => $this->firstMonth->period_month->toDateString(),
        'rate_type' => 'percentage',
        'rate_snapshot' => 15,
        'computed_amount' => '2250.00',
        'status' => 'void',
        'voided_at' => now(),
        'calculated_by_user_id' => $this->staff->id,
    ]);
    expect(true)->toBeTrue();
});
