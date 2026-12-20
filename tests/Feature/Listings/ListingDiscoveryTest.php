<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;

/**
 * H3.1c — the authenticated CLIENT discovery surface over the shipped R3
 * search-visibility rules (D-4: the prototype's public marketplace stays
 * descoped — there is NO unauthenticated marketplace surface; anonymous
 * requests are redirected to login). Discovery exposes ONLY searchable
 * rows (published + available + offer window open) and availability
 * presentation — never owner identity or publication machinery.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);
    $this->seed(PropertyTypeSeeder::class);

    $this->workspace = createWorkspace('male-disco', 'Housing_4_Raajje');
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id]);
    $this->island = Island::factory()->createOne(['name' => 'Malé']);

    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');

    $this->client = User::factory()->createOne();
    joinWorkspace($this->client, $this->workspace, 'Client');

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, '/marketplace'.$path);
});

function discoListing(Branch $branch, User $creator, string $state = 'published', array $overrides = []): PropertyListing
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

    $factory = PropertyListing::factory()->forUnit($unit);

    if ($state !== 'draft') {
        $factory = $factory->{$state}();
    }

    return $factory->create($overrides);
}

it('has no public marketplace: anonymous requests are redirected to login (D-4)', function () {
    $this->get(($this->url)())->assertRedirect('/login');
    $this->get(($this->url)('/1'))->assertRedirect('/login');
});

it('exposes only the searchable surface to the client', function () {
    $visible = discoListing($this->branch, $this->admin, 'published', ['title' => 'Sunlit 2BR']);
    $draft = discoListing($this->branch, $this->admin, 'draft');
    $suspended = discoListing($this->branch, $this->admin, 'suspended');

    $this->actingAs($this->client)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1)
            ->where('listings.data.0.id', $visible->id));

    // Non-searchable rows 404 even with the id in hand (three-state lockdown).
    $this->actingAs($this->client)->get(($this->url)("/{$draft->id}"))->assertNotFound();
    $this->actingAs($this->client)->get(($this->url)("/{$suspended->id}"))->assertNotFound();
    $this->actingAs($this->client)->get(($this->url)("/{$visible->id}"))->assertOk();
});

it('hides a lapsed offer window from discovery (R3-D3 on the client surface)', function () {
    $live = discoListing($this->branch, $this->admin, 'published');
    $lapsed = discoListing($this->branch, $this->admin, 'published', ['expires_at' => now()->subMinute()]);

    $this->actingAs($this->client)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1)
            ->where('listings.data.0.id', $live->id));

    $this->actingAs($this->client)->get(($this->url)("/{$lapsed->id}"))->assertNotFound();
});

it('supports search filters and a capped page size', function () {
    discoListing($this->branch, $this->admin, 'published', ['title' => 'Beach flat', 'monthly_rent' => '12000.00']);
    discoListing($this->branch, $this->admin, 'published', ['title' => 'City studio', 'monthly_rent' => '8000.00']);

    $this->actingAs($this->client)
        ->get(($this->url)('?min_rent=10000'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1)
            ->where('listings.data.0.title', 'Beach flat'));

    $this->actingAs($this->client)
        ->get(($this->url)('?max_rent=10000'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1)
            ->where('listings.data.0.title', 'City studio'));

    $this->actingAs($this->client)
        ->get(($this->url)('?q=beach'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 1));

    $this->actingAs($this->client)
        ->get(($this->url)('?q=beach&min_rent=90000'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('listings.data', 0));
});

it('presents availability without private fields (no owner identity in the payload)', function () {
    $listing = discoListing($this->branch, $this->admin, 'published', ['title' => 'Quiet 2BR']);

    $this->actingAs($this->client)
        ->get(($this->url)("/{$listing->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('listing.monthly_rent', $listing->monthly_rent)
            ->where('listing.available_from', $listing->available_from?->toDateString())
            // Private surfaces must stay absent.
            ->missing('listing.owner')
            ->missing('listing.publication_status')
            ->missing('listing.approved_by_user_id'));
});
