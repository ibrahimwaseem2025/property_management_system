<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R3 — search visibility and the isolation suite (kit pattern):
 * two workspaces, mirrored branches, every surface asserted from BOTH sides.
 * `scopeSearchable` (published + available + unexpired offer) rides the
 * BelongsToWorkspace global scope; branch_id is stamped and queryable, but
 * there is NO automatic branch-level visibility (UD-01 stays gated —
 * recorded deviation, workspace-scoped only).
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->wsA = createWorkspace('male-branch', 'Malé Workspace');
    $this->wsB = createWorkspace('hulhumale-branch', 'Hulhumalé Workspace');

    $this->staffA = User::factory()->create();
    joinWorkspace($this->staffA, $this->wsA, 'Admin');
    $this->staffB = User::factory()->create();
    joinWorkspace($this->staffB, $this->wsB, 'Admin');

    $this->branchA = Branch::factory()->create(['workspace_id' => $this->wsA->id, 'slug' => 'male']);
    $this->branchB = Branch::factory()->create(['workspace_id' => $this->wsB->id, 'slug' => 'hulhumale']);
    $this->type = PropertyType::factory()->create();
    $this->islandA = Island::factory()->create(['name' => 'Malé']);
    $this->islandB = Island::factory()->create(['name' => 'Hulhumalé']);

    $this->ownerA = OwnerProfile::factory()->active()->create(['workspace_id' => $this->wsA->id]);
    $this->ownerB = OwnerProfile::factory()->active()->create(['workspace_id' => $this->wsB->id]);

    $this->publishedA = makeListing($this->wsA, $this->branchA, $this->islandA, $this->ownerA, 'published');
    $this->publishedB = makeListing($this->wsB, $this->branchB, $this->islandB, $this->ownerB, 'published');
});

/**
 * Build a listing (with its property + unit + ownership) for one side of
 * the A/B matrix. `$state` is a PropertyListingFactory state method name.
 */
function makeListing(
    Workspace $workspace,
    Branch $branch,
    Island $island,
    OwnerProfile $owner,
    string $state = 'published',
): PropertyListing {
    $test = test();

    $property = Property::factory()->create([
        'workspace_id' => $workspace->id,
        'branch_id' => $branch->id,
        'property_type_id' => $test->type->id,
        'island_id' => $island->id,
        'created_by_user_id' => $test->staffA->id,
    ]);
    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $workspace->id,
        'property_id' => $property->id,
        'unit_code' => 'A-1', // pinned: the factory's random code can collide
    ]);
    PropertyOwnership::factory()->create([
        'workspace_id' => $workspace->id,
        'property_id' => $property->id,
        'owner_profile_id' => $owner->id,
        'recorded_by_user_id' => $test->staffA->id,
    ]);

    return PropertyListing::factory()
        ->forUnit($unit)
        ->{$state}()
        ->create();
}

it('shows branch A exactly its own searchable listings — never branch B, never cross-workspace', function () {
    app(WorkspaceContext::class)->set($this->wsA);

    $searchable = PropertyListing::query()->searchable()->get();

    expect($searchable)->toHaveCount(1)
        ->and($searchable->first()->id)->toBe($this->publishedA->id)
        ->and($searchable->first()->workspace_id)->toBe($this->wsA->id);

    // And the plain model scope agrees with the searchable scope.
    expect(PropertyListing::query()->count())->toBe(1);

    app(WorkspaceContext::class)->set($this->wsB);
    expect(PropertyListing::query()->searchable()->count())->toBe(1)
        ->and(PropertyListing::query()->searchable()->first()->workspace_id)->toBe($this->wsB->id);

    // A cross-workspace row is invisible to A (assertBelongs 404 pattern).
    app(WorkspaceContext::class)->set($this->wsA);
    expect(PropertyListing::query()->whereKey($this->publishedB->id)->exists())->toBeFalse();

    app(WorkspaceContext::class)->set(null);
});

it('stamps the branch and lets callers filter by it, without UD-01 branch visibility', function () {
    // The listing inherits its property's branch (NOT NULL, composite FK).
    expect($this->publishedA->refresh()->branch_id)->toBe($this->branchA->id)
        ->and($this->publishedB->refresh()->branch_id)->toBe($this->branchB->id);

    // Branch filtering is an explicit query, always workspace-safe.
    app(WorkspaceContext::class)->set($this->wsA);
    expect(PropertyListing::query()->searchable()->where('branch_id', $this->branchA->id)->count())->toBe(1);

    // UD-01 GATED: within one workspace there is no automatic branch
    // narrowing — a workspace-level staff member searches both branches.
    makeListing($this->wsA, $this->branchA, $this->islandA, $this->ownerA, 'published');
    expect(PropertyListing::query()->searchable()->count())->toBe(2);

    app(WorkspaceContext::class)->set(null);
});

it('prevents raw-insert cross-workspace references on every composite FK', function () {
    $unitA = PropertyUnit::query()->whereKey($this->publishedA->property_unit_id)->first();

    $violations = [
        // listing.workspace_id vs foreign property
        fn () => DB::table('property_listings')->insert([
            'workspace_id' => $this->wsB->id, 'property_id' => $unitA->property_id,
            'property_unit_id' => $unitA->id, 'owner_profile_id' => $this->ownerB->id,
            'branch_id' => $this->branchB->id, 'listing_reference' => 'LST-XX-00001',
            'title' => 'Rogue', 'monthly_rent' => 10000, 'currency_code' => 'MVR',
            'availability_status' => 'available', 'publication_status' => 'draft',
            'created_by_user_id' => $this->staffB->id, 'created_at' => now(), 'updated_at' => now(),
        ]),
        // listing.workspace_id vs foreign unit
        fn () => DB::table('property_listings')->insert([
            'workspace_id' => $this->wsB->id, 'property_id' => $this->publishedB->property_id,
            'property_unit_id' => $unitA->id, 'owner_profile_id' => $this->ownerB->id,
            'branch_id' => $this->branchB->id, 'listing_reference' => 'LST-XX-00002',
            'title' => 'Rogue', 'monthly_rent' => 10000, 'currency_code' => 'MVR',
            'availability_status' => 'available', 'publication_status' => 'draft',
            'created_by_user_id' => $this->staffB->id, 'created_at' => now(), 'updated_at' => now(),
        ]),
        // listing.workspace_id vs foreign owner profile
        fn () => DB::table('property_listings')->insert([
            'workspace_id' => $this->wsB->id, 'property_id' => $this->publishedB->property_id,
            'property_unit_id' => $this->publishedB->property_unit_id, 'owner_profile_id' => $this->ownerA->id,
            'branch_id' => $this->branchB->id, 'listing_reference' => 'LST-XX-00003',
            'title' => 'Rogue', 'monthly_rent' => 10000, 'currency_code' => 'MVR',
            'availability_status' => 'available', 'publication_status' => 'draft',
            'created_by_user_id' => $this->staffB->id, 'created_at' => now(), 'updated_at' => now(),
        ]),
        // listing.workspace_id vs foreign branch
        fn () => DB::table('property_listings')->insert([
            'workspace_id' => $this->wsB->id, 'property_id' => $this->publishedB->property_id,
            'property_unit_id' => $this->publishedB->property_unit_id, 'owner_profile_id' => $this->ownerB->id,
            'branch_id' => $this->branchA->id, 'listing_reference' => 'LST-XX-00004',
            'title' => 'Rogue', 'monthly_rent' => 10000, 'currency_code' => 'MVR',
            'availability_status' => 'available', 'publication_status' => 'draft',
            'created_by_user_id' => $this->staffB->id, 'created_at' => now(), 'updated_at' => now(),
        ]),
        // history.workspace_id vs foreign listing
        fn () => DB::table('listing_status_history')->insert([
            'workspace_id' => $this->wsB->id, 'listing_id' => $this->publishedA->id,
            'old_status' => 'draft', 'new_status' => 'published',
            'created_at' => now(),
        ]),
    ];

    foreach ($violations as $violation) {
        expect($violation)->toThrow(QueryException::class);
    }
});

it('carries the (workspace_id, id) anchor unique on both tables', function () {
    foreach (['property_listings', 'listing_status_history'] as $table) {
        $uniques = collect(DB::select("PRAGMA index_list('{$table}')"))
            ->filter(fn ($idx) => $idx->unique == 1)
            ->flatMap(fn ($idx) => DB::select("PRAGMA index_info('{$idx->name}')"))
            ->pluck('name')
            ->values();

        expect($uniques)->toContain('workspace_id')->toContain('id');
    }
});

it('allows the same listing_reference in two different workspaces', function () {
    // References are unique per WORKSPACE (LST-… sequences are workspace-
    // scoped); the same reference string across workspaces is legal.
    $unitB2 = PropertyUnit::factory()->create([
        'workspace_id' => $this->wsB->id,
        'property_id' => $this->publishedB->property_id,
        'unit_code' => 'B-2', // never collides with the factory-made A-1
    ]);

    $shared = PropertyListing::factory()->forUnit($unitB2)->create([
        'listing_reference' => $this->publishedA->listing_reference,
    ]);

    expect($shared->listing_reference)->toBe($this->publishedA->listing_reference)
        ->and(PropertyListing::query()->count())->toBe(3);
});

it('indexes the search-facing status pair for the published+available scan', function () {
    $indexes = collect(DB::select("PRAGMA index_list('property_listings')"))
        ->flatMap(fn ($idx) => collect(DB::select("PRAGMA index_info('{$idx->name}')"))
            ->map(fn ($col) => ['index' => $idx->name, 'column' => $col->name]))
        ->groupBy('index')
        ->filter(fn ($cols) => $cols->pluck('column')->contains('publication_status')
            && $cols->pluck('column')->contains('availability_status'));

    expect($indexes)->not->toBeEmpty();
});
