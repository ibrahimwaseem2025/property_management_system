<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Support\Facades\Schema;

/**
 * Phase R3 — listing_status_history (FINAL-INTEGRATED-SCHEMA §2.4.2): the
 * append-only walk of a listing. Written exclusively by ListingLifecycle
 * (and, later, the R4/R6 availability writers); rows cascade with their
 * listing; `created_at` only — history is never updated.
 */
beforeEach(function () {
    $this->seed(ModuleSeeder::class);

    $this->workspace = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->island = Island::factory()->create();
    $this->branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->type = PropertyType::factory()->create();
    $this->ownerProfile = OwnerProfile::factory()->active()->create(['workspace_id' => $this->workspace->id]);

    $property = Property::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'created_by_user_id' => $this->staff->id,
    ]);
    $this->unit = PropertyUnit::factory()->create([
        'workspace_id' => $this->workspace->id,
        'property_id' => $property->id,
    ]);
    PropertyOwnership::factory()->create([
        'workspace_id' => $this->workspace->id,
        'property_id' => $property->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'recorded_by_user_id' => $this->staff->id,
    ]);

    $this->listing = PropertyListing::factory()->forUnit($this->unit)->create();
});

it('is append-only: created_at only, no updated_at column', function () {
    expect(Schema::hasColumn('listing_status_history', 'updated_at'))->toBeFalse();

    $row = ListingStatusHistory::query()->create([
        'workspace_id' => $this->workspace->id,
        'listing_id' => $this->listing->id,
        'old_status' => 'draft',
        'new_status' => 'published',
        'changed_by_user_id' => $this->staff->id,
        'reason' => 'first publication',
    ]);

    expect($row->created_at)->not->toBeNull()
        ->and($row->updated_at)->toBeNull();

    // Re-saving the row leaves the created_at untouched (never an update walk).
    $createdAt = $row->created_at;
    $row->save();
    expect($row->refresh()->created_at->equalTo($createdAt))->toBeTrue();
});

it('keeps the full walk with actor and reason, in chronological order', function () {
    $this->travel(1)->hours();
    ListingStatusHistory::factory()->forListing($this->listing)->create([
        'old_status' => 'draft',
        'new_status' => 'published',
        'changed_by_user_id' => $this->staff->id,
        'reason' => 'approved for publication',
    ]);

    $this->travel(1)->hours();
    ListingStatusHistory::factory()->forListing($this->listing)->create([
        'old_status' => 'published',
        'new_status' => 'suspended',
        'changed_by_user_id' => $this->staff->id,
        'reason' => 'owner holiday',
    ]);

    $walk = ListingStatusHistory::query()
        ->with('changer')
        ->where('listing_id', $this->listing->id)
        ->orderBy('id')
        ->get();

    expect($walk)->toHaveCount(2)
        ->and($walk[0]->new_status)->toBe('published')
        ->and($walk[0]->reason)->toBe('approved for publication')
        ->and($walk[0]->changer?->id)->toBe($this->staff->id)
        ->and($walk[1]->new_status)->toBe('suspended')
        ->and($walk[1]->old_status)->toBe('published');
});

it('allows system rows without an actor (scheduled expiry)', function () {
    $row = ListingStatusHistory::factory()->forListing($this->listing)->create([
        'old_status' => 'published',
        'new_status' => 'expired',
        'changed_by_user_id' => null,
        'reason' => 'scheduled expiry',
    ]);

    expect($row->changed_by_user_id)->toBeNull()
        ->and($row->changer)->toBeNull()
        ->and($row->reason)->toBe('scheduled expiry');
});

it('cascades with its listing but never leaves orphaned rows', function () {
    $listing = PropertyListing::factory()->forUnit($this->unit)->create();
    ListingStatusHistory::factory()->forListing($listing)->count(3)->create();

    expect(ListingStatusHistory::query()->where('listing_id', $listing->id)->count())->toBe(3);

    // A listing has no soft delete — a hard delete takes its history along.
    $listing->forceDelete();

    expect(ListingStatusHistory::query()->where('listing_id', $listing->id)->count())->toBe(0);
});

it('is workspace-scoped like every listing row', function () {
    $other = Workspace::factory()->create();
    $foreignListing = PropertyListing::factory()->inWorkspace($other)->create();

    ListingStatusHistory::factory()->forListing($this->listing)->create();
    ListingStatusHistory::factory()->forListing($foreignListing)->create();

    // No workspace context: both rows (history rows follow their listing).
    expect(ListingStatusHistory::query()->count())->toBe(2);

    app(WorkspaceContext::class)->set($this->workspace);
    expect(ListingStatusHistory::query()->count())->toBe(1)
        ->and(ListingStatusHistory::query()->first()->workspace_id)->toBe($this->workspace->id);

    app(WorkspaceContext::class)->set(null);
});
