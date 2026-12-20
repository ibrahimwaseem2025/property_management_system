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

/**
 * H3.1a/b — the staff LISTING HTTP surface, test-first: branch-scoped
 * reads (UD-01 via BranchAccess), the ST-02 lifecycle transitions over
 * HTTP with business failures mapped to 422, the terminal-withdrawn rule,
 * reason validation, and the 404-pattern isolation (foreign workspace AND
 * foreign branch).
 *
 * Inertia page components for these routes land with the H5.x frontend
 * slices — the HTTP contract (status, payload shape, authZ) is what this
 * suite pins.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);
    $this->seed(PropertyTypeSeeder::class);

    $this->workspace = createWorkspace('male-h31', 'Housing_4_Raajje');
    $this->branchA = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'name' => 'Malé']);
    $this->branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'name' => 'Hulhumalé']);
    $this->island = Island::factory()->createOne(['name' => 'Malé']);

    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');

    $this->staff = User::factory()->createOne();
    joinWorkspace($this->staff, $this->workspace, 'Staff');
    $this->staff->branches()->attach($this->branchA->id);

    $this->publisher = User::factory()->createOne();
    joinWorkspace($this->publisher, $this->workspace, 'Branch Manager');
    $this->publisher->branches()->attach($this->branchA->id);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, '/listings'.$path);
});

function h31Listing(Branch $branch, User $creator, string $state = 'draft', array $overrides = []): PropertyListing
{
    $test = test();

    $property = Property::factory()->createOne([
        'workspace_id' => $branch->workspace_id,
        'branch_id' => $branch->id,
        'property_type_id' => PropertyType::query()->firstOrFail()->id,
        'island_id' => $test->island->id,
        'created_by_user_id' => $creator->id,
    ]);
    $unit = PropertyUnit::factory()->createOne([
        'workspace_id' => $branch->workspace_id,
        'property_id' => $property->id,
        'unit_code' => 'U-1',
        'bedrooms' => 2,
    ]);
    $owner = OwnerProfile::factory()->active()->createOne([
        'workspace_id' => $branch->workspace_id,
    ]);
    PropertyOwnership::factory()->createOne([
        'workspace_id' => $branch->workspace_id,
        'property_id' => $property->id,
        'owner_profile_id' => $owner->id,
        'recorded_by_user_id' => $creator->id,
    ]);

    $factory = PropertyListing::factory()->forUnit($unit);

    // 'draft' is the factory's default publication status; the named
    // states cover the other publication positions.
    if ($state !== 'draft') {
        $factory = $factory->{$state}();
    }

    return $factory->create($overrides);
}

it('refuses the staff index without a listing permission', function () {
    $outsider = User::factory()->createOne();
    joinWorkspace($outsider, $this->workspace, 'Client');

    $this->actingAs($outsider)->get(($this->url)())->assertForbidden();
});

it('lists listings with pagination and search filters', function () {
    h31Listing($this->branchA, $this->admin, 'published', ['title' => 'Seaside 2BR flat']);
    h31Listing($this->branchA, $this->admin, 'draft', ['title' => 'Backroom draft']);

    $this->actingAs($this->admin)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('listings.data', 2)
            ->where('can_publish', true));

    $this->actingAs($this->admin)
        ->get(($this->url)('?publication_status=published'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1));

    $this->actingAs($this->admin)
        ->get(($this->url)('?q=seaside'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1)
            ->where('listings.data.0.title', 'Seaside 2BR flat'));
});

it('scopes the staff index to the assigned branches (UD-01) and never leaks via the branch filter', function () {
    h31Listing($this->branchA, $this->admin, 'published');
    h31Listing($this->branchB, $this->admin, 'published');

    $this->actingAs($this->staff)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1)
            ->where('listings.data.0.branch.id', $this->branchA->id)
            ->where('visible_branches', fn ($branches) => count($branches) === 1));

    // A foreign branch filter cannot widen the allow-list.
    $this->actingAs($this->staff)
        ->get(($this->url)('?branch_id='.$this->branchB->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('listings.data', []));

    // The admin sees both branches.
    $this->actingAs($this->admin)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 2));
});

it('404s a foreign-workspace listing on show and history', function () {
    $foreign = createWorkspace('foreign-h31');
    $foreignAdmin = User::factory()->createOne();
    joinWorkspace($foreignAdmin, $foreign, 'Admin');
    $foreignBranch = Branch::factory()->createOne(['workspace_id' => $foreign->id]);
    $listing = h31Listing($foreignBranch, $foreignAdmin, 'published');

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$listing->id}"))
        ->assertNotFound();

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$listing->id}/history"))
        ->assertNotFound();
});

it('404s a cross-branch listing for restricted staff but serves the owner (identity path)', function () {
    $foreignBranchListing = h31Listing($this->branchB, $this->admin, 'published');

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$foreignBranchListing->id}"))
        ->assertNotFound();

    // The listing's owner reads their OWN offer without any branch
    // assignment (identity-based viewOwn bypasses the staff gate).
    $ownListing = h31Listing($this->branchB, $this->admin, 'published');
    $ownerUser = User::factory()->createOne();
    joinWorkspace($ownerUser, $this->workspace, 'Owner');
    $ownerProfile = OwnerProfile::query()->whereKey($ownListing->owner_profile_id)->firstOrFail();
    OwnerProfile::query()->whereKey($ownerProfile->id)->update(['user_id' => $ownerUser->id]);

    $this->actingAs($ownerUser)
        ->get(($this->url)("/{$ownListing->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('listing.id', $ownListing->id));
});

it('publishes a draft over HTTP and records the status history', function () {
    $listing = h31Listing($this->branchA, $this->admin, 'draft');

    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/publish"))
        ->assertRedirect();

    $listing->refresh();
    expect($listing->publication_status->value)->toBe('published')
        ->and($listing->approved_by_user_id)->toBe($this->publisher->id)
        ->and(ListingStatusHistory::query()->where('listing_id', $listing->id)->count())->toBe(1);

    // A staff member WITHOUT the publish permission cannot.
    $this->actingAs($this->staff)
        ->post(($this->url)("/{$listing->id}/publish"))
        ->assertNotFound();
});

it('suspends and republishes (suspended → published) with a mandatory reason', function () {
    $listing = h31Listing($this->branchA, $this->admin, 'published');

    // Missing reason → validation error, nothing changed.
    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/suspend"), [])
        ->assertSessionHasErrors('reason');

    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/suspend"), ['reason' => 'Photos under review'])
        ->assertRedirect();

    expect($listing->refresh()->publication_status->value)->toBe('suspended');

    // Republish rides the publish endpoint (suspended → published is an
    // approved transition).
    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/publish"))
        ->assertRedirect();

    expect($listing->refresh()->publication_status->value)->toBe('published');
});

it('treats withdrawn as terminal: republishing a withdrawn offer is a 422, not a 500', function () {
    $listing = h31Listing($this->branchA, $this->admin, 'published');

    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/withdraw"), ['reason' => 'Owner request'])
        ->assertRedirect();

    expect($listing->refresh()->publication_status->value)->toBe('withdrawn');

    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/publish"))
        ->assertSessionHasErrors('publication_status');
});

it('withdraws with a mandatory reason and the offer leaves the searchable surface', function () {
    $listing = h31Listing($this->branchA, $this->admin, 'published');

    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/withdraw"), [])
        ->assertSessionHasErrors('reason');

    $this->actingAs($this->publisher)
        ->post(($this->url)("/{$listing->id}/withdraw"), ['reason' => 'Owner request'])
        ->assertRedirect();

    expect(PropertyListing::query()->searchable()->whereKey($listing->id)->exists())->toBeFalse();
});
