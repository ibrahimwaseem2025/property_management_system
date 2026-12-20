expect($row->valid_from->toDateString())->toBe('2026-01-15')
        ->and($row->valid_until)->toBeNull()
        ->and($row->verification_status->value)->toBe('unverified')
        ->and($row->isCurrent())->toBeTrue();
});

it('enforces the percentage bounds at the database level (0 < p ≤ 100)', function () {
    // 0 and negative are impossible.
    expect(CatalogInspection::probeViolation(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->ownerA->id,
        'ownership_percentage' => 0,
        'valid_from' => '2026-01-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect(CatalogInspection::probeViolation(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->ownerA->id,
        'ownership_percentage' => 100.01,
        'valid_from' => '2026-01-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect($undivided->ownership_percentage)->toBeNull();
});

it('supports co-ownership and derives the current shares', function () {
    // The 60/40 co-ownership shape the demo dataset needs.
    ownership($this->property, $this->ownerA, ['ownership_percentage' => 60, 'valid_from' => '2025-03-01']);
    ownership($this->property, $this->ownerB, ['ownership_percentage' => 40, 'valid_from' => '2025-03-01']);

    $current = $this->property->currentOwnerships();

    expect($current)->toHaveCount(2)
        ->and($current->sum(fn (PropertyOwnership $o) => (float) $o->ownership_percentage))->toBe(100.0)
        ->and($this->property->currentOwnershipSum())->toBe(100.0)
        ->and($this->property->currentOwnerProfiles()->pluck('id'))->toContain($this->ownerA->id);
});

it('keeps superseded ownership rows forever (history rule)', function () {
    $original = ownership($this->property, $this->ownerA, [
        'ownership_percentage' => 100,
        'valid_from' => '2024-01-01',
    ]);

    // Ownership transfers to B: A's row is CLOSED (valid_until set), never deleted.
    $original->forceFill(['valid_until' => '2026-06-01'])->save();
    ownership($this->property, $this->ownerB, ['ownership_percentage' => 100, 'valid_from' => '2026-06-01']);

    expect(PropertyOwnership::query()->where('property_id', $this->property->id)->count())->toBe(2)
        ->and($original->refresh()->valid_until->toDateString())->toBe('2026-06-01')
        ->and($original->isCurrent())->toBeFalse()
        ->and($this->property->currentOwnershipSum())->toBe(100.0)
        ->and($this->property->currentOwnerships()->sole()->owner_profile_id)->toBe($this->ownerB->id);
});

it('rejects an end date before the start date (valid_until > valid_from)', function () {
    expect(CatalogInspection::probeViolation(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->ownerA->id,
        'ownership_percentage' => 50,
        'valid_from' => '2026-06-01',
        'valid_until' => '2026-06-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect(CatalogInspection::probeViolation(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $foreignOwner->id, // ← foreign workspace
        'valid_from' => '2026-01-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect(CatalogInspection::probeViolation(fn () => $this->property->forceDelete()))->toBeInstanceOf(QueryException::class);
});
