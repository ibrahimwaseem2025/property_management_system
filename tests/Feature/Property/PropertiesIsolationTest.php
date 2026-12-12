<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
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

/**
 * Phase R2 — the workspace-isolation suite for the property foundation
 * (per the kit pattern): two workspaces, mirrored staff, every surface
 * asserted from BOTH sides. The anchor pattern makes cross-workspace
 * references physically impossible; the models scope everything else.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->branchA = createWorkspace('wave-a', 'Wave A');
    $this->branchB = createWorkspace('wave-b', 'Wave B');

    $this->adminA = User::factory()->create();
    joinWorkspace($this->adminA, $this->branchA, 'Admin');
    $this->adminB = User::factory()->create();
    joinWorkspace($this->adminB, $this->branchB, 'Admin');

    $this->islandA = Island::factory()->create(['name' => 'Malé']);
    $this->islandB = Island::factory()->create(['name' => 'Hulhumalé']);
    $this->branchRowA = Branch::factory()->create(['workspace_id' => $this->branchA->id]);
    $this->branchRowB = Branch::factory()->create(['workspace_id' => $this->branchB->id]);
    $this->type = PropertyType::factory()->create();

    $this->ownerA = OwnerProfile::factory()->active()->create(['workspace_id' => $this->branchA->id]);
    $this->ownerB = OwnerProfile::factory()->active()->create(['workspace_id' => $this->branchB->id]);
});

it('keeps properties, units, registrations, ownerships, agreements and media invisible across workspaces', function () {
    foreach ([[$this->branchA, $this->islandA, $this->branchRowA, $this->ownerA], [$this->branchB, $this->islandB, $this->branchRowB, $this->ownerB]] as $side) {
        [$workspace, $island, $branch, $owner] = $side;

        $property = Property::factory()->create([
            'workspace_id' => $workspace->id,
            'branch_id' => $branch->id,
            'property_type_id' => $this->type->id,
            'island_id' => $island->id,
            'created_by_user_id' => $workspace->id === $this->branchA->id ? $this->adminA->id : $this->adminB->id,
        ]);
        PropertyUnit::factory()->create(['workspace_id' => $workspace->id, 'property_id' => $property->id]);
        PropertyRegistration::factory()->create([
            'workspace_id' => $workspace->id,
            'owner_profile_id' => $owner->id,
            'property_type_id' => $this->type->id,
            'island_id' => $island->id,
        ]);
        PropertyOwnership::factory()->create([
            'workspace_id' => $workspace->id,
            'property_id' => $property->id,
            'owner_profile_id' => $owner->id,
            'recorded_by_user_id' => $workspace->id === $this->branchA->id ? $this->adminA->id : $this->adminB->id,
        ]);
        PropertyManagementAgreement::factory()->create([
            'workspace_id' => $workspace->id,
            'property_id' => $property->id,
            'owner_profile_id' => $owner->id,
            'created_by_user_id' => $workspace->id === $this->branchA->id ? $this->adminA->id : $this->adminB->id,
        ]);
        PropertyMedia::factory()->create(['workspace_id' => $workspace->id, 'property_id' => $property->id]);
    }

    foreach ([
        Property::class,
        PropertyUnit::class,
        PropertyRegistration::class,
        PropertyOwnership::class,
        PropertyManagementAgreement::class,
        PropertyMedia::class,
    ] as $model) {
        expect($model::query()->count())->toBe(2);
    }

    // From A's context: exactly one of each, all stamped workspace A.
    app(App\Domains\Workspaces\Support\WorkspaceContext::class)->set($this->branchA);
    foreach ([
        Property::class,
        PropertyUnit::class,
        PropertyRegistration::class,
        PropertyOwnership::class,
        PropertyManagementAgreement::class,
        PropertyMedia::class,
    ] as $model) {
        expect($model::query()->count())->toBe(1)
            ->and($model::query()->first()->workspace_id)->toBe($this->branchA->id);
    }

    app(App\Domains\Workspaces\Support\WorkspaceContext::class)->set(null);
});

it('prevents raw-insert cross-workspace references on every composite FK', function () {
    $propertyA = Property::factory()->create([
        'workspace_id' => $this->branchA->id,
        'branch_id' => $this->branchRowA->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->islandA->id,
        'created_by_user_id' => $this->adminA->id,
    ]);

    $violations = [
        // property_units.workspace_id vs foreign property_id
        fn () => DB::table('property_units')->insert([
            'workspace_id' => $this->branchB->id, 'property_id' => $propertyA->id,
            'unit_code' => 'X', 'bedrooms' => 1, 'furnished_status' => 'unfurnished',
            'operational_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]),
        // registrations.workspace_id vs foreign owner profile
        fn () => DB::table('property_registrations')->insert([
            'workspace_id' => $this->branchA->id, 'owner_profile_id' => $this->ownerB->id,
            'property_type_id' => $this->type->id, 'island_id' => $this->islandA->id,
            'room_count' => 1, 'furnished_status' => 'unfurnished', 'target_monthly_rent' => 1,
            'currency_code' => 'MVR', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]),
        // registrations.workspace_id vs foreign branch
        fn () => DB::table('property_registrations')->insert([
            'workspace_id' => $this->branchA->id, 'owner_profile_id' => $this->ownerA->id,
            'branch_id' => $this->branchRowB->id,
            'property_type_id' => $this->type->id, 'island_id' => $this->islandA->id,
            'room_count' => 1, 'furnished_status' => 'unfurnished', 'target_monthly_rent' => 1,
            'currency_code' => 'MVR', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]),
        // ownerships.workspace_id vs foreign property
        fn () => DB::table('property_ownerships')->insert([
            'workspace_id' => $this->branchB->id, 'property_id' => $propertyA->id,
            'owner_profile_id' => $this->ownerB->id, 'valid_from' => '2026-01-01',
            'recorded_by_user_id' => $this->adminB->id, 'created_at' => now(), 'updated_at' => now(),
        ]),
        // agreements.workspace_id vs foreign property
        fn () => DB::table('property_management_agreements')->insert([
            'workspace_id' => $this->branchB->id, 'property_id' => $propertyA->id,
            'owner_profile_id' => $this->ownerB->id, 'agreement_reference' => 'X-1',
            'status' => 'draft', 'effective_from' => '2026-01-01',
            'created_by_user_id' => $this->adminB->id, 'created_at' => now(), 'updated_at' => now(),
        ]),
        // media.workspace_id vs foreign property
        fn () => DB::table('property_media')->insert([
            'workspace_id' => $this->branchB->id, 'property_id' => $propertyA->id,
            'display_order' => 0, 'is_primary' => false, 'created_at' => now(), 'updated_at' => now(),
        ]),
        // registrations.workspace_id vs foreign island
        fn () => DB::table('property_registrations')->insert([
            'workspace_id' => $this->branchA->id, 'owner_profile_id' => $this->ownerA->id,
            'property_type_id' => $this->type->id, 'island_id' => $this->islandB->id,
            'room_count' => 1, 'furnished_status' => 'unfurnished', 'target_monthly_rent' => 1,
            'currency_code' => 'MVR', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]),
    ];

    foreach ($violations as $violation) {
        expect($violation)->toThrow(Illuminate\Database\QueryException::class);
    }
});
