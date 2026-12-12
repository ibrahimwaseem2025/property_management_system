<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Files\Models\FileItem;
use App\Domains\Geography\Models\Island;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyMedia;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R2 — property_media: gallery metadata OVER the kit's file_items
 * (files themselves are never duplicated). Primary-image uniqueness, display
 * ordering, the historical row that survives file removal (SET NULL), and
 * the CASCADE that takes gallery metadata with its property.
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
        'property_code' => 'H4R-ML-00021',
    ]);
});

it('attaches metadata to a file item with caption and display order', function () {
    $file = FileItem::factory()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->staff->id]);

    $media = PropertyMedia::factory()->create([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'file_item_id' => $file->id,
        'caption' => 'Street view',
        'display_order' => 2,
    ]);

    expect($media->caption)->toBe('Street view')
        ->and($media->display_order)->toBe(2)
        ->and($media->is_primary)->toBeFalse()
        ->and($media->fileItem->is($file))->toBeTrue();
});

it('enforces one primary image per property (partial unique + service check)', function () {
    $primary = PropertyMedia::factory()->create([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'is_primary' => true,
    ]);

    // A second primary row is physically impossible.
    expect(fn () => DB::table('property_media')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'file_item_id' => null,
        'is_primary' => true,
        'display_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Multiple non-primary rows are fine.
    $others = PropertyMedia::factory()->count(2)->create([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
    ]);

    expect($others->every(fn (PropertyMedia $m) => $m->is_primary === false))->toBeTrue()
        ->and($this->property->primaryMedia()->is($primary))->toBeTrue();
});

it('keeps the metadata row historical when the file item is removed (SET NULL)', function () {
    $file = FileItem::factory()->create(['workspace_id' => $this->workspace->id, 'user_id' => $this->staff->id]);
    $media = PropertyMedia::factory()->create([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
        'file_item_id' => $file->id,
        'caption' => 'Removed later',
    ]);

    $file->forceDelete();

    expect($media->refresh()->file_item_id)->toBeNull()
        ->and($media->caption)->toBe('Removed later');
});

it('dies with its property (CASCADE) but never before the property row is truly gone', function () {
    PropertyMedia::factory()->count(3)->create([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->property->id,
    ]);

    expect(PropertyMedia::query()->count())->toBe(3);

    // Soft delete of the property keeps the gallery.
    $this->property->delete();
    expect(PropertyMedia::query()->count())->toBe(3);

    // True removal cascades the gallery rows.
    DB::table('properties')->where('id', $this->property->id)->delete();
    expect(PropertyMedia::query()->count())->toBe(0);
});
