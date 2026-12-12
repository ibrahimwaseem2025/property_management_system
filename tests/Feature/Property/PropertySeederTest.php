<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Property\Models\PropertyMedia;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\PropertyDemoSeeder;

use function Pest\Laravel\seed;

/**
 * Phase R2 — the PropertyDemoSeeder dataset contract (roadmap §R2):
 * registrations in draft/submitted/approved states; a single-unit Malé
 * apartment; a 3-unit Hulhumalé building; one 60/40 co-ownership; one
 * percentage agreement. Every row respects workspace/branch boundaries,
 * lifecycle rules and the reference-allocation scheme.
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

it('seeds the roadmap registration states and property shapes', function () {
    seed(PropertyDemoSeeder::class);

    $workspace = Workspace::query()->where('slug', (string) config('workspaces.default_workspace_slug', 'default'))->sole();

    // Registrations exist in the three demo states.
    $registrations = PropertyRegistration::query()->where('workspace_id', $workspace->id)->get();
    expect($registrations->count())->toBeGreaterThanOrEqual(3)
        ->and($registrations->pluck('status')->map->value->unique()->values())->toContain('draft')
        ->and($registrations->pluck('status')->map->value->unique()->values())->toContain('submitted')
        ->and($registrations->pluck('status')->map->value->unique()->values())->toContain('approved');

    // Every approved registration converted into a property + unit + ownership.
    $approved = $registrations->filter(fn (PropertyRegistration $r) => $r->status->value === 'approved');
    expect($approved->every(fn (PropertyRegistration $r) => $r->approved_property_id !== null))->toBeTrue();

    // A single-unit Malé apartment and a 3-unit Hulhumalé building.
    $male = Island::query()->where('name', 'Malé')->sole();
    $hulhumale = Island::query()->where('name', 'Hulhumalé')->sole();

    $maleProperty = Property::query()->where('workspace_id', $workspace->id)->where('island_id', $male->id)->sole();
    expect($maleProperty->units()->count())->toBe(1);

    $hulhumaleProperty = Property::query()->where('workspace_id', $workspace->id)->where('island_id', $hulhumale->id)->sole();
    expect($hulhumaleProperty->units()->count())->toBe(3);

    // 60/40 co-ownership exists somewhere in the dataset.
    $coOwned = PropertyOwnership::query()
        ->where('workspace_id', $workspace->id)
        ->whereNotNull('ownership_percentage')
        ->get()
        ->groupBy('property_id')
        ->filter(fn ($rows) => count($rows) === 2 && (float) $rows->min('ownership_percentage') === 40.0);
    expect($coOwned->isNotEmpty())->toBeTrue();

    // One percentage management agreement.
    expect(PropertyManagementAgreement::query()
        ->where('workspace_id', $workspace->id)
        ->where('fee_type', 'percentage')
        ->exists())->toBeTrue();

    // Property codes follow the allocation scheme and are unique per workspace.
    $codes = Property::query()->where('workspace_id', $workspace->id)->pluck('property_code');
    expect($codes->count())->toBe($codes->unique()->count())
        ->and($codes->every(fn ($code) => preg_match('/^H4R-(ML|HM)-\d{5}$/', (string) $code) === 1))->toBeTrue();

    // Branches derived from coverage: Malé property → Malé branch, etc.
    $maleBranch = Branch::query()->where('workspace_id', $workspace->id)->where('slug', 'male')->sole();
    expect($maleProperty->branch_id)->toBe($maleBranch->id);
});

it('is idempotent: seeding twice neither duplicates nor corrupts the dataset', function () {
    seed(PropertyDemoSeeder::class);
    $firstRun = [
        'properties' => Property::query()->count(),
        'registrations' => PropertyRegistration::query()->count(),
        'units' => PropertyUnit::query()->count(),
        'ownerships' => PropertyOwnership::query()->count(),
        'agreements' => PropertyManagementAgreement::query()->count(),
        'media' => PropertyMedia::query()->count(),
    ];

    seed(PropertyDemoSeeder::class);

    expect([
        'properties' => Property::query()->count(),
        'registrations' => PropertyRegistration::query()->count(),
        'units' => PropertyUnit::query()->count(),
        'ownerships' => PropertyOwnership::query()->count(),
        'agreements' => PropertyManagementAgreement::query()->count(),
        'media' => PropertyMedia::query()->count(),
    ])->toBe($firstRun);
});

it('never burns reference numbers beyond the created properties (gaps acceptable, monotonic kept)', function () {
    seed(PropertyDemoSeeder::class);

    $workspace = Workspace::query()->where('slug', (string) config('workspaces.default_workspace_slug', 'default'))->sole();
    $sequence = DB::table('workspace_sequences')
        ->where('workspace_id', $workspace->id)
        ->where('sequence_type', 'property')
        ->first();

    expect($sequence)->not->toBeNull()
        ->and((int) $sequence->current_value)->toBeGreaterThanOrEqual(Property::query()->where('workspace_id', $workspace->id)->count());
});
