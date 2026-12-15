<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Services\ListingLifecycle;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Phase R3 — the THREE-STATE RULE (FINAL-INTEGRATED-SCHEMA §7.2) and the
 * availability write-path lockdown:
 *
 *  - Unit `operational_status`  = physical condition (staff-managed, R2);
 *  - Listing `availability_status` = the OFFER state — `reserved` is written
 *    by the application service in R4, `rented`/`available` ONLY by the lease
 *    service in R6;
 *  - Occupancy = derived from the active lease, stored nowhere.
 *
 * "Written only by the lease service" is enforced structurally: the status
 * columns are NOT mass-assignable and ListingLifecycle exposes no
 * availability setter — there is no staff path that can write them.
 */
beforeEach(function () {
    $this->seed(ModuleSeeder::class);

    $this->workspace = Workspace::factory()->create();
    $this->manager = User::factory()->create();
    $this->island = Island::factory()->create(['name' => 'Malé']);
    $this->branch = Branch::factory()->create(['workspace_id' => $this->workspace->id, 'slug' => 'male']);
    $this->type = PropertyType::factory()->create();

    $this->ownerProfile = OwnerProfile::factory()->active()->create([
        'workspace_id' => $this->workspace->id,
    ]);

    $this->lifecycle = app(ListingLifecycle::class);
});

function offerUnit(): PropertyUnit
{
    $test = test();

    $property = Property::factory()->create([
        'workspace_id' => $test->workspace->id,
        'branch_id' => $test->branch->id,
        'property_type_id' => $test->type->id,
        'island_id' => $test->island->id,
        'created_by_user_id' => $test->manager->id,
    ]);

    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $test->workspace->id,
        'property_id' => $property->id,
    ]);

    PropertyOwnership::factory()->create([
        'workspace_id' => $test->workspace->id,
        'property_id' => $property->id,
        'owner_profile_id' => $test->ownerProfile->id,
        'recorded_by_user_id' => $test->manager->id,
    ]);

    return $unit;
}

// ── Vocabulary and defaults ─────────────────────────────────────────────────

it('drafts every listing as available and keeps the approved availability vocabulary', function () {
    $listing = PropertyListing::factory()->forUnit(offerUnit())->create();

    expect($listing->availability_status)->toBe(ListingAvailabilityStatus::Available)
        ->and($listing->publication_status)->toBe(ListingPublicationStatus::Draft);

    // The approved vocabulary (FINAL-INTEGRATED-SCHEMA §2.4.1) — no more, no less.
    expect(array_map(fn ($case) => $case->value, ListingAvailabilityStatus::cases()))->toBe([
        'available', 'reserved', 'rented', 'under_maintenance', 'unavailable',
    ]);
});

it('keeps the three axes separate: no availability on the unit, no occupancy anywhere', function () {
    foreach (['property_units', 'property_listings'] as $table) {
        $columns = collect(DB::select("PRAGMA table_info('{$table}')"))->pluck('name');
        expect($columns)->not->toContain('occupancy_status')->not->toContain('is_occupied');
    }

    $columns = collect(DB::select("PRAGMA table_info('property_units')"))->pluck('name');
    expect($columns)->not->toContain('availability_status');

    // The listing carries availability — that is its whole purpose.
    expect(collect(DB::select("PRAGMA table_info('property_listings')"))->pluck('name'))->toContain('availability_status');
});

// ── Searchable = published + available (plus the offer window) ──────────────

it('surfaces only published + available listings in search', function () {
    $unit = offerUnit();

    $match = PropertyListing::factory()->forUnit($unit)->published()->create();
    PropertyListing::factory()->forUnit($unit)->create(); // draft — not searchable
    PropertyListing::factory()->forUnit($unit)->reserved()->published()->create();
    PropertyListing::factory()->forUnit($unit)->rented()->published()->create();
    PropertyListing::factory()->forUnit($unit)->underMaintenance()->published()->create();
    PropertyListing::factory()->forUnit($unit)->unavailable()->published()->create();
    PropertyListing::factory()->forUnit($unit)->withdrawn()->create();
    PropertyListing::factory()->forUnit($unit)->expired()->create();

    $searchable = PropertyListing::query()->searchable()->get();

    expect(PropertyListing::query()->count())->toBe(8)
        ->and($searchable)->toHaveCount(1)
        ->and($searchable->first()->id)->toBe($match->id);
});

it('keeps lifecycle publication actions from ever touching availability', function () {
    $listing = PropertyListing::factory()->forUnit(offerUnit())->create();

    $this->lifecycle->publish($listing, actor: $this->manager);
    expect($listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available);

    $this->lifecycle->suspend($listing, actor: $this->manager, reason: 'pause');
    expect($listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available);

    $this->lifecycle->expire($listing);
    expect($listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available);

    $this->lifecycle->withdraw($listing->refresh(), actor: $this->manager, reason: 'done');
    expect($listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available);
});

// ── No staff path to rented/available ───────────────────────────────────────

it('silently discards staff-style mass assignment of both status columns', function () {
    $unit = offerUnit();

    // A "staff write" through the model: statuses are NOT fillable, so the
    // assignment is dropped and the columns keep their lifecycle defaults.
    $listing = PropertyListing::create([
        'workspace_id' => $unit->workspace_id,
        'property_id' => $unit->property_id,
        'property_unit_id' => $unit->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'branch_id' => $unit->property->branch_id,
        'listing_reference' => 'LST-ML-99001',
        'title' => 'Smuggled offer',
        'monthly_rent' => '15000.00',
        'currency_code' => 'MVR',
        'created_by_user_id' => $this->manager->id,
        'publication_status' => 'published',
        'availability_status' => 'rented',
        'published_at' => now(),
    ]);

    // The dropped assignments never reach the row: the DB defaults apply
    // (draft + available), and the instance agrees once refreshed.
    $listing->refresh();

    expect($listing->publication_status)->toBe(ListingPublicationStatus::Draft)
        ->and($listing->availability_status)->toBe(ListingAvailabilityStatus::Available)
        ->and($listing->published_at)->toBeNull();

    // The update path is equally sealed.
    $listing->update(['availability_status' => 'rented', 'publication_status' => 'published']);
    expect($listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available)
        ->and($listing->publication_status)->toBe(ListingPublicationStatus::Draft);
});

it('exposes no availability setter on the lifecycle or the model', function () {
    // Reflection sweep: neither the lifecycle nor the model carries a public
    // method that accepts/writes ListingAvailabilityStatus — R4 (reserved)
    // and R6 (rented/available) own that column through their own services.
    foreach ([ListingLifecycle::class, PropertyListing::class] as $class) {
        $setters = collect((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->filter(fn (ReflectionMethod $m) => str_contains(strtolower($m->getName()), 'availab'))
            // Query scopes filter search results — they are not writers.
            ->reject(fn (ReflectionMethod $m) => str_starts_with($m->getName(), 'scope'))
            ->map(fn (ReflectionMethod $m) => $m->getName())
            ->values();

        expect($setters)->toBeEmpty("{$class} must not expose availability mutators");
    }

    // And the lifecycle never asks for an availability argument anywhere.
    foreach ((new ReflectionClass(ListingLifecycle::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        foreach ($method->getParameters() as $parameter) {
            $type = (string) $parameter->getType();
            expect($type)->not->toContain('ListingAvailabilityStatus');
        }
    }
});

it('never writes an availability transition into the status history', function () {
    $listing = PropertyListing::factory()->forUnit(offerUnit())->create();
    $this->lifecycle->publish($listing, actor: $this->manager);
    $this->lifecycle->suspend($listing, actor: $this->manager, reason: 'pause');

    $statuses = ListingStatusHistory::query()->where('listing_id', $listing->id)->pluck('new_status');

    expect($statuses->all())->toBe(['published', 'suspended']);
});
