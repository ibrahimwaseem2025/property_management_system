<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;

/**
 * Phase R2 — property_ownerships: the authoritative dated ownership history
 * (multi-owner capable). Percentage bounds at the database level, valid_from/
 * valid_until dating, current-ownership derivation, and the no-history-loss
 * rule (superseded rows are kept forever).
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->island = Island::factory()->create();
    $this->branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->type = PropertyType::factory()->create();

    $this->property = Property::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'created_by_user_id' => $this->staff->id,
        'property_code' => 'H4R-ML-00007',
    ]);

    $this->ownerA = OwnerProfile::factory()->active()->create(['workspace_id' => $this->workspace->id]);
    $this->ownerB = OwnerProfile::factory()->active()->create(['workspace_id' => $this->workspace->id]);
});

function ownership(Property $property, OwnerProfile $owner, array $attrs = []): PropertyOwnership
{
    return PropertyOwnership::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'owner_profile_id' => $owner->id,
        'recorded_by_user_id' => test()->staff->id,
        ...$attrs,
    ]);
}

it('records a dated current ownership: valid_from set, valid_until NULL', function () {
    $row = ownership($this->property, $this->ownerA, [
        'ownership_percentage' => 100,
        'valid_from' => '2026-01-15',
    ]);

    expect($row->valid_from->toDateString())->toBe('2026-01-15')
        ->and($row->valid_until)->toBeNull()
        ->and($row->verification_status->value)->toBe('unverified')
        ->and($row->isCurrent())->toBeTrue();
});

it('enforces the percentage bounds at the database level (0 < p ≤ 100)', function () {
    // 0 and negative are impossible.
    expect(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->ownerA->id,
        'ownership_percentage' => 0,
        'valid_from' => '2026-01-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // > 100 is impossible.
    expect(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->ownerA->id,
        'ownership_percentage' => 100.01,
        'valid_from' => '2026-01-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // NULL percentage (undivided ownership) is allowed.
    $undivided = ownership($this->property, $this->ownerA, ['ownership_percentage' => null]);
    expect($undivided->ownership_percentage)->toBeNull();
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
    expect(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $this->ownerA->id,
        'ownership_percentage' => 50,
        'valid_from' => '2026-06-01',
        'valid_until' => '2026-06-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('cannot point at a foreign workspace owner profile (composite FK)', function () {
    $foreign = Workspace::factory()->create();
    $foreignOwner = OwnerProfile::factory()->active()->create(['workspace_id' => $foreign->id]);

    expect(fn () => DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $foreignOwner->id, // ← foreign workspace
        'valid_from' => '2026-01-01',
        'recorded_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('cannot be orphaned from its property: deleting the property is RESTRICTed while ownership exists', function () {
    ownership($this->property, $this->ownerA, ['ownership_percentage' => 100]);

    // Properties are soft-delete models, so the RESTRICT shows on force delete.
    expect(fn () => $this->property->forceDelete())->toThrow(QueryException::class);
});
