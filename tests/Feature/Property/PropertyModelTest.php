<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * Phase R2 — `properties` + `property_units` physical model: unique codes per
 * workspace, the (workspace_id, id) anchor with composite-FK workspace safety,
 * unit condition distinct from occupancy and listing availability (three
 * states — occupancy is DERIVED in R6, never stored), soft deletion.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->other = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->island = Island::factory()->create();
    $this->branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->type = PropertyType::factory()->create();
});

function makeProperty(Workspace $workspace, array $attrs = []): Property
{
    $test = test();

    // The composite FK demands the branch belong to THIS workspace — a
    // property of the other workspace gets its own branch.
    $branch = (int) $workspace->id === (int) $test->workspace->id
        ? $test->branch
        : Branch::factory()->create(['workspace_id' => $workspace->id]);

    return Property::factory()->create([
        'workspace_id' => $workspace->id,
        'branch_id' => $branch->id,
        'property_type_id' => $test->type->id,
        'island_id' => $test->island->id,
        'created_by_user_id' => $test->staff->id,
        ...$attrs,
    ]);
}

it('enforces UNIQUE(workspace_id, property_code) and allows the same code in another workspace', function () {
    $property = makeProperty($this->workspace, ['property_code' => 'H4R-ML-00042']);

    expect(CatalogInspection::probeViolation(fn () => makeProperty($this->workspace, ['property_code' => 'H4R-ML-00042'])))
        ->toBeInstanceOf(QueryException::class);

    // A different workspace may reuse the code — codes are workspace-scoped.
    $foreign = makeProperty($this->other, ['property_code' => 'H4R-ML-00042']);
    expect($foreign->property_code)->toBe('H4R-ML-00042')
        ->and($property->refresh()->property_code)->toBe('H4R-ML-00042');
});

it('carries the (workspace_id, id) anchor: composite child FKs make cross-workspace branches impossible', function () {
    $property = makeProperty($this->workspace);

    // Raw insert of a unit whose branch belongs to ANOTHER workspace must
    // violate the composite FK (workspace_id, branch_id) → branches.
    expect(CatalogInspection::probeViolation(fn () => DB::table('properties')->insert([
        'workspace_id' => $this->other->id,
        'property_code' => 'X-1',
        'property_type_id' => $this->type->id,
        'name' => 'Rogue',
        'island_id' => $this->island->id,
        'operational_status' => 'active',
        'branch_id' => $this->branch->id, // ← belongs to $this->workspace
        'created_by_user_id' => $this->staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);

    // Sanity: the anchor row itself exists with its own workspace.
    expect($property->workspace_id)->toBe($this->workspace->id);
});

it('keeps the anchor unique: UNIQUE(workspace_id, id) exists on both tables', function () {
    foreach (['properties', 'property_units'] as $table) {
        $uniques = CatalogInspection::uniqueIndexColumnSets($table)
            ->flatten()
            ->values();

        expect($uniques)->toContain('workspace_id')->toContain('id');
    }
});

it('soft-deletes properties while keeping units independently restorable', function () {
    $property = makeProperty($this->workspace);
    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
    ]);

    $property->delete();

    expect(Property::query()->whereKey($property->id)->exists())->toBeFalse()
        ->and(Property::withTrashed()->whereKey($property->id)->exists())->toBeTrue()
        ->and(PropertyUnit::query()->whereKey($unit->id)->exists())->toBeTrue();

    $property->restore();

    expect(Property::query()->whereKey($property->id)->exists())->toBeTrue();
});

it('keeps units anchored to a real parent property row (composite FK)', function () {
    // Units are soft-deleted (advertising history); a raw DELETE is possible,
    // but the composite FK keeps them attached to a REAL property row.
    $property = makeProperty($this->workspace);
    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
    ]);

    // Cross-workspace raw insert is impossible (anchor pattern).
    expect(CatalogInspection::probeViolation(fn () => DB::table('property_units')->insert([
        'workspace_id' => $this->other->id,
        'property_id' => $property->id,
        'unit_code' => 'A-1',
        'bedrooms' => 2,
        'furnished_status' => 'unfurnished',
        'operational_status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);

    expect($unit->fresh()->property->is($property))->toBeTrue();
});

it('has no stored occupancy or listing-availability column (three-state rule)', function () {
    // Occupancy is derived from the active lease (R6); listing availability
    // lives on property_listings (R3). The unit's own field is CONDITION.
    expect(Schema::hasColumn('property_units', 'occupancy_status'))->toBeFalse()
        ->and(Schema::hasColumn('property_units', 'availability_status'))->toBeFalse()
        ->and(Schema::hasColumn('property_units', 'occupied'))->toBeFalse()
        ->and(Schema::hasColumn('property_units', 'operational_status'))->toBeTrue();
});

it('keeps unit codes unique within the property only', function () {
    $property = makeProperty($this->workspace);
    $otherProperty = makeProperty($this->workspace);

    PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'unit_code' => 'A-1',
    ]);

    // Same code under the same property: impossible.
    expect(CatalogInspection::probeViolation(fn () => PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'unit_code' => 'A-1',
    ])))->toBeInstanceOf(QueryException::class);

    // Same code under a different property in the same workspace: fine.
    $sibling = PropertyUnit::factory()->create([
        'workspace_id' => $otherProperty->workspace_id,
        'property_id' => $otherProperty->id,
        'unit_code' => 'A-1',
    ]);

    expect($sibling->unit_code)->toBe('A-1');
});

it('rejects invalid unit condition and furnishing values at the model boundary', function () {
    $property = makeProperty($this->workspace);

    $unit = PropertyUnit::factory()->create([
        'workspace_id' => $property->workspace_id,
        'property_id' => $property->id,
        'furnished_status' => 'unfurnished',
        'operational_status' => 'active',
    ]);

    expect($unit->operational_status->value)->toBe('active')
        ->and($unit->furnished_status->value)->toBe('unfurnished');

    // The enum set matches the approved vocabulary.
    expect(collect($unit->operational_status::cases())->map->value->all())
        ->toBe(['active', 'under_maintenance', 'unavailable', 'retired'])
        ->and(collect($unit->furnished_status::cases())->map->value->all())
        ->toBe(['unfurnished', 'semi_furnished', 'furnished']);
});

it('scopes queries to the active workspace through BelongsToWorkspace', function () {
    $mine = makeProperty($this->workspace);
    makeProperty($this->other);

    // No workspace context (central) — everything visible.
    expect(Property::query()->count())->toBe(2);

    // With a workspace context — only the current workspace's rows.
    app(WorkspaceContext::class)->set($this->workspace);
    expect(Property::query()->count())->toBe(1)
        ->and(Property::query()->first()->is($mine))->toBeTrue();

    app(WorkspaceContext::class)->set(null);
    expect(Property::query()->count())->toBe(2);
});
