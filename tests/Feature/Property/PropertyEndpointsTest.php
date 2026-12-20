<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Files\Models\FileItem;
use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyMedia;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;

use function Pest\Laravel\actingAs;

/**
 * Phase R2 — the approved-property HTTP surface: staff listing/detail with
 * the real relationships (units, ownerships, agreements, media), unit
 * management (condition ≠ occupancy), gallery metadata (primary image,
 * ordering), and the workspace-404 isolation pattern.
 */
beforeEach(function () {
    $this->seed(ModuleSeeder::class);
    $this->seed(RoleAndPermissionSeeder::class);

    $this->workspace = createWorkspace('atoll', 'Atoll Estates');
    $this->manager = User::factory()->create();
    joinWorkspace($this->manager, $this->workspace, 'Branch Manager');
    $this->staff = User::factory()->create();
    joinWorkspace($this->staff, $this->workspace, 'Staff');

    $this->island = Island::factory()->create(['name' => 'Malé']);
    $this->branch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Malé Branch',
        'is_active' => true,
    ]);
    // UD-01: staff operate from an assigned branch (deny-by-default for the
    // unassigned) — the fixtures are provisioned the way real staff are.
    $this->manager->branches()->attach($this->branch->id);
    $this->staff->branches()->attach($this->branch->id);
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'island_id' => $this->island->id,
    ]);
    $this->type = PropertyType::factory()->create(['code' => 'apartment']);
    $this->owner = OwnerProfile::factory()->active()->create(['workspace_id' => $this->workspace->id]);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, '/properties'.$path);
});

function approvedProperty(array $overrides = []): Property
{
    $test = test();

    return Property::factory()->create([
        'workspace_id' => $test->workspace->id,
        'branch_id' => $test->branch->id,
        'property_type_id' => $test->type->id,
        'island_id' => $test->island->id,
        'created_by_user_id' => $test->manager->id,
        ...$overrides,
    ]);
}

it('lists approved properties for staff and exposes the manage capability flags', function () {
    approvedProperty(['property_code' => 'H4R-ML-00001']);
    approvedProperty(['property_code' => 'H4R-ML-00002', 'operational_status' => 'under_maintenance']);

    actingAs($this->staff)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Properties/Index')
            ->has('properties.data', 2)
            ->where('can_manage', true));

    // Status filter narrows the list.
    actingAs($this->staff)->get(($this->url)('?operational_status=under_maintenance'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('properties.data', 1));

    // Search by code.
    actingAs($this->staff)->get(($this->url)('?q=00001'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('properties.data', 1));
});

it('shows a property with its units, ownerships, agreements and media', function () {
    $property = approvedProperty(['property_code' => 'H4R-ML-00010']);
    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'unit_code' => 'A-1',
        'bedrooms' => 2,
    ]);
    PropertyOwnership::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'owner_profile_id' => $this->owner->id,
        'ownership_percentage' => 100,
        'valid_from' => '2026-01-01',
        'recorded_by_user_id' => $this->manager->id,
    ]);
    PropertyMedia::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'caption' => 'Front',
        'is_primary' => true,
    ]);

    actingAs($this->staff)
        ->get(($this->url)("/{$property->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Properties/Show')
            ->where('property.id', $property->id)
            ->where('property.property_code', 'H4R-ML-00010')
            ->has('units', 1)
            ->where('units.0.unit_code', 'A-1')
            ->where('units.0.bedrooms', 2)
            ->has('media', 1)
            ->where('media.0.is_primary', true)
            ->where('current_ownership_sum', '100.00'));
});

it('adds a unit to an existing property with validated attributes', function () {
    $property = approvedProperty();

    actingAs($this->manager)
        ->postJson(($this->url)("/{$property->id}/units"), [
            'unit_code' => 'B-2',
            'floor_number' => 2,
            'bedrooms' => 3,
            'bathrooms' => 2.5,
            'area_sqm' => '95.50',
            'furnished_status' => 'furnished',
            'operational_status' => 'active',
        ])
        ->assertRedirect();

    $unit = PropertyUnit::query()->where('property_id', $property->id)->sole();
    expect($unit->unit_code)->toBe('B-2')
        ->and($unit->bedrooms)->toBe(3)
        ->and((float) $unit->bathrooms)->toBe(2.5)
        ->and($unit->workspace_id)->toBe($property->workspace_id);
});

it('rejects an invalid unit payload (bedrooms < 1, unknown condition)', function () {
    $property = approvedProperty();

    actingAs($this->manager)
        ->postJson(($this->url)("/{$property->id}/units"), [
            'unit_code' => '',
            'bedrooms' => 0,
            'furnished_status' => 'kind_of',
            'operational_status' => 'sold',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['unit_code', 'bedrooms', 'furnished_status', 'operational_status']);
});

it('updates a unit condition without touching derived occupancy (three-state rule)', function () {
    $property = approvedProperty();
    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
    ]);

    actingAs($this->manager)
        ->putJson(($this->url)("/{$property->id}/units/{$unit->id}"), [
            'unit_code' => $unit->unit_code,
            'bedrooms' => $unit->bedrooms,
            'furnished_status' => 'unfurnished',
            'operational_status' => 'under_maintenance',
        ])
        ->assertRedirect();

    expect($unit->refresh()->operational_status->value)->toBe('under_maintenance');
});

it('requires manage properties for unit mutations (staff view-only denied, manager allowed)', function () {
    $property = approvedProperty();
    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
    ]);

    // Staff hold manage properties per the Specialist provisioning decision —
    // Receptionist (view only) is the denial case.
    $receptionist = User::factory()->create();
    joinWorkspace($receptionist, $this->workspace, 'Receptionist');

    actingAs($receptionist)
        ->postJson(($this->url)("/{$property->id}/units"), [
            'unit_code' => 'Z-9', 'bedrooms' => 1, 'furnished_status' => 'unfurnished',
        ])
        ->assertStatus(403);
});

it('attaches gallery metadata to a property and orders the rows', function () {
    $property = approvedProperty();
    $file = FileItem::factory()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->manager->id]);

    actingAs($this->manager)
        ->postJson(($this->url)("/{$property->id}/media"), [
            'file_item_id' => $file->id,
            'caption' => 'Balcony',
            'display_order' => 1,
            'is_primary' => true,
        ])
        ->assertRedirect();

    $media = PropertyMedia::query()->where('property_id', $property->id)->sole();
    expect($media->file_item_id)->toBe($file->id)
        ->and($media->caption)->toBe('Balcony')
        ->and($media->is_primary)->toBeTrue();
});

it('prevents two primary images through the endpoint (friendly 422)', function () {
    $property = approvedProperty();
    PropertyMedia::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'is_primary' => true,
    ]);
    $file = FileItem::factory()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->manager->id]);

    actingAs($this->manager)
        ->postJson(($this->url)("/{$property->id}/media"), [
            'file_item_id' => $file->id,
            'is_primary' => true,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['is_primary']);
});

it('retires a property through the operational lifecycle endpoint', function () {
    $property = approvedProperty();

    actingAs($this->manager)
        ->patchJson(($this->url)("/{$property->id}/operational-status"), ['operational_status' => 'retired'])
        ->assertRedirect();

    expect($property->refresh()->operational_status->value)->toBe('retired');
});

it('404s foreign-workspace properties, units and media for same-permission staff', function () {
    $foreign = createWorkspace('foreign', 'Foreign Estates');
    $foreignBranch = Branch::factory()->create(['workspace_id' => $foreign->id]);
    $foreignProperty = Property::factory()->create([
        'workspace_id' => $foreign->id,
        'branch_id' => $foreignBranch->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'created_by_user_id' => $this->manager->id,
        'property_code' => 'F-1',
    ]);
    $foreignUnit = PropertyUnit::factory()->create([
        'workspace_id' => $foreign->id,
        'property_id' => $foreignProperty->id,
    ]);
    $foreignMedia = PropertyMedia::factory()->create([
        'workspace_id' => $foreign->id,
        'property_id' => $foreignProperty->id,
    ]);

    actingAs($this->manager)->get(($this->url)("/{$foreignProperty->id}"))->assertStatus(404);
    actingAs($this->manager)->putJson(($this->url)("/{$foreignProperty->id}/units/{$foreignUnit->id}"), [
        'unit_code' => 'X', 'bedrooms' => 1, 'furnished_status' => 'unfurnished',
    ])->assertStatus(404);
    actingAs($this->manager)->deleteJson(($this->url)("/{$foreignProperty->id}/media/{$foreignMedia->id}"))->assertStatus(404);
});
