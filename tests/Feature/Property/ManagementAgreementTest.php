<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;

/**
 * Phase R2 — property_management_agreements: the mandate under which the
 * company manages a property, and the FEE-RULE SOURCE for management_fees
 * (R7). Per U5 there is no universal commission: fee terms are captured per
 * agreement (percentage or fixed amount). Effective ranges for one property
 * must not overlap (service rule), and agreement references are unique per
 * workspace.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->island = Island::factory()->create();
    $this->branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->type = PropertyType::factory()->create();
    $this->owner = OwnerProfile::factory()->active()->create(['workspace_id' => $this->workspace->id]);

    $this->property = Property::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'created_by_user_id' => $this->staff->id,
        'property_code' => 'H4R-ML-00011',
    ]);
});

function agreement(Property $property, array $attrs = []): PropertyManagementAgreement
{
    return PropertyManagementAgreement::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'owner_profile_id' => test()->owner->id,
        'created_by_user_id' => test()->staff->id,
        ...$attrs,
    ]);
}

it('captures percentage fee terms (the R7 fee source — no universal rate assumed)', function () {
    $row = agreement($this->property, [
        'agreement_reference' => 'AGR-2026-001',
        'status' => 'active',
        'effective_from' => '2026-01-01',
        'fee_type' => 'percentage',
        'fee_value' => 7.5,
        'signed_at' => '2025-12-20 10:00:00',
        'management_scope' => 'Rent collection, viewings, maintenance coordination',
    ]);

    expect($row->status->value)->toBe('active')
        ->and($row->fee_type->value)->toBe('percentage')
        ->and((float) $row->fee_value)->toBe(7.5)
        ->and($row->signed_at->format('Y-m-d H:i'))->toBe('2025-12-20 10:00')
        ->and($row->isActive())->toBeTrue();

    // The same column carries a fixed monthly amount for fixed agreements.
    $fixed = agreement($this->property, [
        'agreement_reference' => 'AGR-2026-002',
        'fee_type' => 'fixed_amount',
        'fee_value' => 1500,
    ]);

    expect($fixed->fee_type->value)->toBe('fixed_amount')
        ->and((float) $fixed->fee_value)->toBe(1500.0);
});

it('enforces UNIQUE(workspace_id, agreement_reference)', function () {
    agreement($this->property, ['agreement_reference' => 'AGR-DUP']);

    expect(fn () => agreement($this->property, ['agreement_reference' => 'AGR-DUP']))
        ->toThrow(QueryException::class);
});

it('rejects an overlapping effective range for the same property (service rule)', function () {
    agreement($this->property, [
        'agreement_reference' => 'AGR-A',
        'status' => 'active',
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-31',
    ]);

    // Overlapping start inside the existing range.
    expect(fn () => $this->property->assertNoAgreementOverlap(
        effectiveFrom: '2026-06-01',
        effectiveUntil: '2027-06-01',
    ))->toThrow(InvalidArgumentException::class);

    // Overlapping end inside the existing range.
    expect(fn () => $this->property->assertNoAgreementOverlap(
        effectiveFrom: '2025-06-01',
        effectiveUntil: '2026-06-15',
    ))->toThrow(InvalidArgumentException::class);

    // Fully enclosing the existing range.
    expect(fn () => $this->property->assertNoAgreementOverlap(
        effectiveFrom: '2025-01-01',
        effectiveUntil: '2027-12-31',
    ))->toThrow(InvalidArgumentException::class);
});

it('permits adjacent and other-property ranges', function () {
    agreement($this->property, [
        'agreement_reference' => 'AGR-A',
        'status' => 'active',
        'effective_from' => '2026-01-01',
        'effective_until' => '2026-12-31',
    ]);

    // Touching but non-overlapping ranges are fine.
    $this->property->assertNoAgreementOverlap('2027-01-01', '2027-12-31');
    $this->property->assertNoAgreementOverlap('2024-01-01', '2025-12-31');

    // Another property in the same workspace is unaffected.
    $second = Property::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'created_by_user_id' => $this->staff->id,
        'property_code' => 'H4R-ML-00012',
    ]);
    $second->assertNoAgreementOverlap('2026-06-01', '2026-06-30');

    expect(true)->toBeTrue();
});

it('treats open-ended agreements as extending indefinitely (NULL effective_until)', function () {
    agreement($this->property, [
        'agreement_reference' => 'AGR-OPEN',
        'status' => 'active',
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);

    expect(fn () => $this->property->assertNoAgreementOverlap('2030-01-01', null))
        ->toThrow(InvalidArgumentException::class);
});

it('cannot mandate via a foreign-workspace owner (composite FK)', function () {
    $foreign = Workspace::factory()->create();
    $foreignOwner = OwnerProfile::factory()->active()->create(['workspace_id' => $foreign->id]);

    expect(fn () => DB::table('property_management_agreements')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'owner_profile_id' => $foreignOwner->id,
        'agreement_reference' => 'AGR-F',
        'status' => 'draft',
        'effective_from' => '2026-01-01',
        'created_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('expires the active agreement so only one is authoritative at a time', function () {
    $first = agreement($this->property, [
        'agreement_reference' => 'AGR-1',
        'status' => 'active',
        'effective_from' => '2026-01-01',
    ]);

    // Starting a second mandate supersedes the first (expired, kept for fees history).
    $first->forceFill(['status' => 'expired'])->save();

    $second = agreement($this->property, [
        'agreement_reference' => 'AGR-2',
        'status' => 'active',
        'effective_from' => '2027-01-01',
    ]);

    expect($first->refresh()->status->value)->toBe('expired')
        ->and($second->status->value)->toBe('active')
        ->and($this->property->activeAgreement()->is($second))->toBeTrue();
});
