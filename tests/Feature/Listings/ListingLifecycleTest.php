<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Exceptions\InvalidListingTransition;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Services\ListingLifecycle;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Phase R3 — the listing lifecycle (FINAL-INTEGRATED-SCHEMA §2.4.1, §7.1 #4).
 * A listing is the client-visible advertisement of a unit, deliberately
 * separate from the property record, the unit's condition and the actual
 * occupancy. Publication is gated: property approved (active), ownership
 * valid for the listing's owner, unit operational_status = active, owner
 * profile active. `rented`/`available` have NO staff path here — they are
 * written by the lease service in R6 (see ListingAvailabilityTest).
 */
beforeEach(function () {
    $this->seed(ModuleSeeder::class);

    $this->workspace = Workspace::factory()->create();
    $this->manager = User::factory()->create();
    $this->island = Island::factory()->create(['name' => 'Malé']);
    $this->branch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Malé Branch',
        'slug' => 'male', // config: male → ML (LST-ML-… references)
        'is_active' => true,
    ]);
    $this->type = PropertyType::factory()->create(['code' => 'apartment']);

    $this->ownerUser = User::factory()->create();
    $this->ownerProfile = OwnerProfile::factory()->active()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->ownerUser->id,
    ]);

    $this->lifecycle = app(ListingLifecycle::class);
});

/**
 * A fully listable unit: active property (approved), active unit, a current
 * ownership row for the active demo owner — everything the publish gate
 * demands.
 */
function listableUnit(): PropertyUnit
{
    $test = test();

    $property = Property::factory()->create([
        'workspace_id' => $test->workspace->id,
        'branch_id' => $test->branch->id,
        'property_type_id' => $test->type->id,
        'island_id' => $test->island->id,
        'created_by_user_id' => $test->manager->id,
        'operational_status' => 'active',
    ]);

    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $test->workspace->id,
        'property_id' => $property->id,
        'unit_code' => 'A-1',
        'operational_status' => 'active',
    ]);

    PropertyOwnership::factory()->create([
        'workspace_id' => $test->workspace->id,
        'property_id' => $property->id,
        'owner_profile_id' => $test->ownerProfile->id,
        'valid_from' => now()->subMonth()->toDateString(),
        'recorded_by_user_id' => $test->manager->id,
    ]);

    return $unit;
}

/**
 * A draft listing anchored to the canonical listable unit.
 */
function draftListing(): PropertyListing
{
    return PropertyListing::factory()->forUnit(listableUnit())->create([
        'title' => 'Sea-facing 2-bedroom apartment',
    ]);
}

// ── Publication ─────────────────────────────────────────────────────────────

it('publishes a draft listing through the full gate: draft → published', function () {
    $listing = draftListing();

    $this->lifecycle->publish($listing, actor: $this->manager);

    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Published)
        ->and($listing->published_at)->not->toBeNull()
        ->and($listing->approved_by_user_id)->toBe($this->manager->id)
        ->and(ListingStatusHistory::query()->where('listing_id', $listing->id)->count())->toBe(1);
});

it('records the publication walk with actor and reason in the history', function () {
    $listing = draftListing();
    $this->lifecycle->publish($listing, actor: $this->manager);
    $this->lifecycle->suspend($listing, actor: $this->manager, reason: 'Photos need refresh');

    $rows = ListingStatusHistory::query()->where('listing_id', $listing->id)->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->old_status)->toBe('draft')
        ->and($rows[0]->new_status)->toBe('published')
        ->and($rows[0]->changed_by_user_id)->toBe($this->manager->id)
        ->and($rows[1]->old_status)->toBe('published')
        ->and($rows[1]->new_status)->toBe('suspended')
        ->and($rows[1]->reason)->toBe('Photos need refresh');
});

it('re-publishes from suspended after the gate is re-checked', function () {
    $listing = draftListing();
    $this->lifecycle->publish($listing, actor: $this->manager);
    $this->lifecycle->suspend($listing, actor: $this->manager, reason: 'temporarily');

    $this->lifecycle->publish($listing, actor: $this->manager);

    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Published)
        ->and(ListingStatusHistory::query()->where('listing_id', $listing->id)->count())->toBe(3);
});

it('re-publishes an expired listing (gate re-checked)', function () {
    $listing = draftListing();
    $this->lifecycle->publish($listing, actor: $this->manager);
    $this->lifecycle->expire($listing);

    $this->lifecycle->publish($listing, actor: $this->manager);

    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Published)
        ->and($listing->approved_by_user_id)->toBe($this->manager->id);
});

// ── The publish gate ────────────────────────────────────────────────────────

it('refuses publication when the property is not operationally active', function () {
    foreach (['inactive', 'under_maintenance', 'retired'] as $condition) {
        $unit = listableUnit();
        $unit->property->forceFill(['operational_status' => $condition])->save();
        $listing = PropertyListing::factory()->forUnit($unit)->create();

        try {
            $this->lifecycle->publish($listing, actor: $this->manager);
            $this->fail("Publication should be blocked for property status {$condition}");
        } catch (InvalidListingTransition) {
            expect($listing->refresh()->publication_status->value)->toBe('draft');
        }
    }
});

it('refuses publication when the property is soft-deleted', function () {
    $unit = listableUnit();
    $unit->property->delete();
    $listing = PropertyListing::factory()->forUnit($unit)->create();

    $this->lifecycle->publish($listing, actor: $this->manager);
})->throws(InvalidListingTransition::class);

it('refuses publication when the unit is not in working order', function () {
    foreach (['under_maintenance', 'unavailable', 'retired'] as $condition) {
        $unit = listableUnit();
        $unit->forceFill(['operational_status' => $condition])->save();
        $listing = PropertyListing::factory()->forUnit($unit)->create();

        try {
            $this->lifecycle->publish($listing, actor: $this->manager);
            $this->fail("Publication should be blocked for unit status {$condition}");
        } catch (InvalidListingTransition) {
            expect($listing->refresh()->publication_status->value)->toBe('draft');
        }
    }
});

it('refuses publication when the unit is soft-deleted', function () {
    $unit = listableUnit();
    $listing = PropertyListing::factory()->forUnit($unit)->create();
    $unit->delete();

    $this->lifecycle->publish($listing, actor: $this->manager);
})->throws(InvalidListingTransition::class);

it('refuses publication when the ownership for the listing owner is no longer current', function () {
    $unit = listableUnit();
    $listing = PropertyListing::factory()->forUnit($unit)->create();

    // The ownership history closes: the owner's share ended yesterday.
    PropertyOwnership::query()
        ->where('property_id', $unit->property_id)
        ->where('owner_profile_id', $this->ownerProfile->id)
        ->update(['valid_until' => now()->subDay()->toDateString()]);

    $this->lifecycle->publish($listing, actor: $this->manager);
})->throws(InvalidListingTransition::class);

it('refuses publication for an ownership share that has not started yet', function () {
    $unit = listableUnit();

    // The share runs tomorrow → next week; today the listing's owner holds
    // no current share (valid_from in the future must not count).
    PropertyOwnership::query()
        ->where('property_id', $unit->property_id)
        ->where('owner_profile_id', $this->ownerProfile->id)
        ->update(['valid_from' => now()->addWeek()->toDateString()]);

    $listing = PropertyListing::factory()->forUnit($unit)->create();

    $this->lifecycle->publish($listing, actor: $this->manager);
})->throws(InvalidListingTransition::class);

it('refuses publication when the owner profile is not active', function () {
    foreach (['pending', 'suspended'] as $status) {
        $unit = listableUnit();
        $listing = PropertyListing::factory()->forUnit($unit)->create();
        $this->ownerProfile->forceFill(['status' => $status])->save();

        try {
            $this->lifecycle->publish($listing, actor: $this->manager);
            $this->fail("Publication should be blocked for owner status {$status}");
        } catch (InvalidListingTransition) {
            expect($listing->refresh()->publication_status->value)->toBe('draft')
                ->and(PropertyListing::query()->whereKey($listing->id)->count())->toBe(1);
        }

        $this->ownerProfile->forceFill(['status' => 'active'])->save();
    }
});

it('refuses publication when the owner profile is soft-deleted (AD-07)', function () {
    $unit = listableUnit();
    $listing = PropertyListing::factory()->forUnit($unit)->create();
    $this->ownerProfile->delete();

    $this->lifecycle->publish($listing, actor: $this->manager);
})->throws(InvalidListingTransition::class);

// ── Suspend / withdraw / expire ─────────────────────────────────────────────

it('suspends a published listing (published → suspended) and takes it off search', function () {
    $listing = draftListing();
    $this->lifecycle->publish($listing, actor: $this->manager);

    $this->lifecycle->suspend($listing, actor: $this->manager, reason: 'Owner requested a pause');

    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Suspended)
        ->and(PropertyListing::query()->searchable()->whereKey($listing->id)->exists())->toBeFalse();
});

it('refuses to suspend without a reason', function () {
    $listing = draftListing();
    $this->lifecycle->publish($listing, actor: $this->manager);

    $this->lifecycle->suspend($listing, actor: $this->manager, reason: '   ');
})->throws(ValidationException::class);

it('withdraws from every non-terminal state with a mandatory reason', function () {
    // draft → withdrawn
    $fromDraft = draftListing();
    $this->lifecycle->withdraw($fromDraft, actor: $this->ownerUser, reason: 'Owner pulled it');

    // published → withdrawn
    $fromPublished = draftListing();
    $this->lifecycle->publish($fromPublished, actor: $this->manager);
    $this->lifecycle->withdraw($fromPublished, actor: $this->ownerUser, reason: 'Owner pulled it');

    // suspended → withdrawn
    $fromSuspended = draftListing();
    $this->lifecycle->publish($fromSuspended, actor: $this->manager);
    $this->lifecycle->suspend($fromSuspended, actor: $this->manager, reason: 'pause');
    $this->lifecycle->withdraw($fromSuspended, actor: $this->ownerUser, reason: 'Owner pulled it');

    // expired → withdrawn
    $fromExpired = draftListing();
    $this->lifecycle->publish($fromExpired, actor: $this->manager);
    $this->lifecycle->expire($fromExpired);
    $this->lifecycle->withdraw($fromExpired, actor: $this->ownerUser, reason: 'Owner pulled it');

    foreach ([$fromDraft, $fromPublished, $fromSuspended, $fromExpired] as $listing) {
        expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Withdrawn)
            ->and(PropertyListing::query()->searchable()->whereKey($listing->id)->exists())->toBeFalse();
    }
});

it('refuses to withdraw without a reason', function () {
    $listing = draftListing();

    $this->lifecycle->withdraw($listing, actor: $this->ownerUser, reason: '');
})->throws(ValidationException::class);

it('expires a published listing without an actor (scheduled transition)', function () {
    $listing = draftListing();
    $this->lifecycle->publish($listing, actor: $this->manager);

    $this->lifecycle->expire($listing);

    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Expired)
        ->and(PropertyListing::query()->searchable()->whereKey($listing->id)->exists())->toBeFalse();

    $row = ListingStatusHistory::query()->where('listing_id', $listing->id)->where('new_status', 'expired')->first();
    expect($row->changed_by_user_id)->toBeNull();
});

it('expires a suspended listing', function () {
    $listing = draftListing();
    $this->lifecycle->publish($listing, actor: $this->manager);
    $this->lifecycle->suspend($listing, actor: $this->manager, reason: 'pause');

    $this->lifecycle->expire($listing);

    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Expired);
});

it('treats a lapsed expires_at as unsearchable even before the scheduler runs', function () {
    $listing = PropertyListing::factory()->forUnit(listableUnit())->expiringAt(now()->subHour())->create();
    $this->lifecycle->publish($listing, actor: $this->manager);

    // Still `published` by status — the scheduled transition has not run —
    // but the offer itself is dead: search must not surface it.
    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Published)
        ->and(PropertyListing::query()->searchable()->whereKey($listing->id)->exists())->toBeFalse();

    $this->lifecycle->expire($listing);
    expect($listing->refresh()->publication_status)->toBe(ListingPublicationStatus::Expired);
});

// ── Illegal transitions ─────────────────────────────────────────────────────

it('forbids illegal transitions (published cannot re-publish, draft cannot suspend/expire, withdrawn is terminal)', function () {
    $published = draftListing();
    $this->lifecycle->publish($published, actor: $this->manager);

    expect(fn () => $this->lifecycle->publish($published->refresh(), actor: $this->manager))
        ->toThrow(InvalidListingTransition::class)
        ->and(fn () => $this->lifecycle->withdraw($published->refresh(), actor: $this->manager, reason: 'x'))
        ->not->toThrow(InvalidListingTransition::class);

    // A draft cannot be suspended or expired — there is no live offer yet.
    $draft = draftListing();
    expect(fn () => $this->lifecycle->suspend($draft, actor: $this->manager, reason: 'x'))
        ->toThrow(InvalidListingTransition::class)
        ->and(fn () => $this->lifecycle->expire($draft))->toThrow(InvalidListingTransition::class);

    // withdrawn is terminal — nothing at all.
    $withdrawn = draftListing();
    $this->lifecycle->withdraw($withdrawn, actor: $this->ownerUser, reason: 'done');
    expect(fn () => $this->lifecycle->publish($withdrawn->refresh(), actor: $this->manager))
        ->toThrow(InvalidListingTransition::class)
        ->and(fn () => $this->lifecycle->suspend($withdrawn->refresh(), actor: $this->manager, reason: 'x'))
        ->toThrow(InvalidListingTransition::class)
        ->and(fn () => $this->lifecycle->withdraw($withdrawn->refresh(), actor: $this->ownerUser, reason: 'again'))
        ->toThrow(InvalidListingTransition::class)
        ->and(fn () => $this->lifecycle->expire($withdrawn->refresh()))->toThrow(InvalidListingTransition::class);
});

// ── Reference allocation ────────────────────────────────────────────────────

it('allocates LST-<branch>-00001 style listing references from the workspace sequence', function () {
    $allocated = $this->lifecycle->allocateReference($this->workspace, $this->branch);

    expect($allocated->reference)->toBe('LST-ML-00001')
        ->and($allocated->type)->toBe('listing');

    $second = $this->lifecycle->allocateReference($this->workspace, $this->branch);
    expect($second->reference)->toBe('LST-ML-00002');

    // Independent per workspace: a second workspace restarts at 00001.
    $otherWorkspace = Workspace::factory()->create();
    $otherBranch = Branch::factory()->create(['workspace_id' => $otherWorkspace->id, 'slug' => 'male']);
    expect($this->lifecycle->allocateReference($otherWorkspace, $otherBranch)->reference)->toBe('LST-ML-00001');

    $sequence = WorkspaceSequence::query()
        ->withoutGlobalScope('workspace')
        ->where('workspace_id', $this->workspace->id)
        ->where('sequence_type', SequenceType::Listing->value)
        ->first();
    expect((int) $sequence->current_value)->toBe(2);
});

it('keeps listing references unique within the workspace', function () {
    $listing = draftListing();

    expect($listing->listing_reference)->toMatch('/^LST-ML-\d{5}$/');

    // The workspace unique on listing_reference rejects a collision.
    PropertyListing::factory()->forUnit(listableUnit())->create([
        'listing_reference' => $listing->listing_reference,
    ]);
})->throws(QueryException::class);
