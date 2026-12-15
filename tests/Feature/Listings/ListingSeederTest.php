<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ListingDemoSeeder;

use function Pest\Laravel\seed;

/**
 * Phase R3 — the ListingDemoSeeder dataset contract (roadmap §R3): one
 * PUBLISHED + AVAILABLE listing (the single-unit Malé 2BR apartment) and
 * one RESERVED listing (the Hulhumalé building's unit A-1). Every walk goes
 * through the real ListingLifecycle publication; the reservation is stamped
 * directly with a history row (R4's ApplicationLifecycle owns the real
 * path — recorded in the phase log, deviation R3-D6).
 */
beforeEach(function () {
    config(['workspaces.default_workspace_slug' => 'default']);

    // The demo dataset rides on the full foundation stack.
    $this->seed([
        RoleAndPermissionSeeder::class,
        WorkspaceSeeder::class,
        UserSeeder::class,
        ModuleSeeder::class,
        GeographySeeder::class,
        BranchSeeder::class,
        BranchServiceAreaSeeder::class,
        PropertyTypeSeeder::class,
        ProfileDemoSeeder::class,
    ]);
});

function demoWorkspace(): Workspace
{
    return Workspace::query()->where('slug', (string) config('workspaces.default_workspace_slug', 'default'))->sole();
}

it('seeds one published/available listing and one reserved listing', function () {
    seed(PropertyDemoSeeder::class);
    seed(ListingDemoSeeder::class);

    $workspace = demoWorkspace();
    $listings = PropertyListing::query()->where('workspace_id', $workspace->id)->get();

    // Exactly the roadmap's two listings.
    expect($listings)->toHaveCount(2);

    $published = $listings->first(fn (PropertyListing $l) => $l->availability_status === ListingAvailabilityStatus::Available);
    $reserved = $listings->first(fn (PropertyListing $l) => $l->availability_status === ListingAvailabilityStatus::Reserved);

    expect($published)->not->toBeNull()
        ->and($reserved)->not->toBeNull();

    // Both are published offers; only the reserved one is off the market.
    expect($published->publication_status)->toBe(ListingPublicationStatus::Published)
        ->and($reserved->publication_status)->toBe(ListingPublicationStatus::Published);

    // The available one is the Malé apartment (2BR single unit), tagged to
    // the Malé branch; the reserved one sits on a Hulhumalé unit.
    $male = Island::query()->where('name', 'Malé')->sole();
    $publishedUnit = PropertyUnit::query()->whereKey($published->property_unit_id)->first();
    $reservedUnit = PropertyUnit::query()->whereKey($reserved->property_unit_id)->first();

    expect($publishedUnit->property->island_id)->toBe($male->id)
        ->and($publishedUnit->bedrooms)->toBe(2)
        ->and($publishedUnit->property->branch->slug)->toBe('male')
        ->and($published->branch_id)->toBe($publishedUnit->property->branch_id)
        ->and($reservedUnit->property->branch->slug)->toBe('hulhumale')
        ->and($reserved->availability_status->value)->toBe('reserved');

    // References carry the branch segment and a workspace-wide counter.
    expect($published->listing_reference)->toMatch('/^LST-ML-\d{5}$/')
        ->and($reserved->listing_reference)->toMatch('/^LST-HM-\d{5}$/');

    // The rent snapshot is present and positive (MVR).
    expect((float) $published->monthly_rent)->toBeGreaterThan(0)
        ->and($published->currency_code)->toBe('MVR')
        ->and($published->published_at)->not->toBeNull()
        ->and($reserved->published_at)->not->toBeNull();

    // Search surfaces exactly the available one.
    expect(PropertyListing::query()->searchable()->count())->toBe(1);
});

it('documents both listings in the status history', function () {
    seed(PropertyDemoSeeder::class);
    seed(ListingDemoSeeder::class);

    $workspace = demoWorkspace();
    $listings = PropertyListing::query()->where('workspace_id', $workspace->id)->get();

    foreach ($listings as $listing) {
        $walk = ListingStatusHistory::query()->where('listing_id', $listing->id)->orderBy('id')->pluck('new_status');

        // The publication walk is always recorded; the reserved offer
        // carries the documented reservation stamp on top.
        expect($walk->all())->toBe(
            $listing->availability_status === ListingAvailabilityStatus::Reserved
                ? ['published', 'reserved']
                : ['published'],
        );

        if ($listing->availability_status === ListingAvailabilityStatus::Reserved) {
            // The reservation is a documented dataset decision, not silence.
            $reason = ListingStatusHistory::query()
                ->where('listing_id', $listing->id)
                ->where('new_status', 'reserved')
                ->value('reason');
            expect($reason)->not->toBeNull()->not->toBe('');
        }
    }
});

it('is idempotent: seeding twice neither duplicates nor corrupts the dataset', function () {
    seed(PropertyDemoSeeder::class);
    seed(ListingDemoSeeder::class);
    seed(ListingDemoSeeder::class);

    $workspace = demoWorkspace();

    expect(PropertyListing::query()->where('workspace_id', $workspace->id)->count())->toBe(2)
        ->and(PropertyListing::query()->searchable()->count())->toBe(1)
        ->and(
            PropertyListing::query()
                ->where('workspace_id', $workspace->id)
                ->where('availability_status', 'reserved')
                ->count()
        )->toBe(1);
});

it('keeps the listing sequence counter aligned with the created listings', function () {
    seed(PropertyDemoSeeder::class);
    seed(ListingDemoSeeder::class);

    $workspace = demoWorkspace();

    $sequence = WorkspaceSequence::query()
        ->withoutGlobalScope('workspace')
        ->where('workspace_id', $workspace->id)
        ->where('sequence_type', SequenceType::Listing->value)
        ->first();

    expect($sequence)->not->toBeNull()
        ->and((int) $sequence->current_value)->toBeGreaterThanOrEqual(
            PropertyListing::query()->where('workspace_id', $workspace->id)->count()
        );
});

it('skips safely when the property foundation is absent (prerequisite guard)', function () {
    // Foundation seeded, but no PropertyDemoSeeder — nothing to list.
    seed(ListingDemoSeeder::class);

    expect(PropertyListing::query()->count())->toBe(0)
        ->and(Property::query()->count())->toBe(0);
});
