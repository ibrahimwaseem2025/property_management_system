<?php

declare(strict_types=1);

use App\Domains\Access\Models\Role;
use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Policies\ListingPolicy;
use App\Domains\Modules\Models\Module;
use App\Domains\Modules\Services\ModuleRegistry;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\seed;

/**
 * Phase R3 — the listings module authorization matrix (roadmap §R3):
 * module `listings` with morph alias `property_listing`; permissions
 * `view listings`, `manage listings`, `publish listings`; owner-facing
 * read of own listings via profile ownership (identity-based, like R1/R2 —
 * no permission involved).
 */
beforeEach(function () {
    config(['workspaces.default_workspace_slug' => 'default']);
});

// ── Module registration ─────────────────────────────────────────────────────

it('registers the listings module with the property_listing morph alias and no file area', function () {
    seed(ModuleSeeder::class);

    $registry = app(ModuleRegistry::class);
    expect($registry->isEnabled('listings'))->toBeTrue();

    $module = Module::query()->where('key', 'listings')->sole();
    expect($module->name)->toBe('Listings')
        ->and($module->morph_alias)->toBe('property_listing')
        ->and($module->capabilities)->toMatchArray(['files' => false, 'log' => true]);
});

it('falls back to config/listings.php before the module row exists', function () {
    // No ModuleSeeder ran: the registry falls back to the config default.
    expect(app(ModuleRegistry::class)->isEnabled('listings'))
        ->toBe((bool) config('listings.enabled', true));
});

it('aliases property_listing in the morph map', function () {
    seed(ModuleSeeder::class);

    expect(Relation::getMorphedModel('property_listing'))->toBe(PropertyListing::class)
        ->and(PropertyListing::query()->getModel()->getMorphClass())->toBe('property_listing');
});

// ── Permission matrix ───────────────────────────────────────────────────────

it('provisions the three listing permissions per the access matrix', function () {
    seed(RoleAndPermissionSeeder::class);

    $matrix = [
        // Admin + Branch Manager run the full listing pipeline.
        'Admin' => ['view listings', 'manage listings', 'publish listings'],
        'Branch Manager' => ['view listings', 'manage listings', 'publish listings'],
        // Staff prepares and edits; publication approval stays manager-level.
        'Staff' => ['view listings', 'manage listings'],
        // Receptionist: front-desk lookups only.
        'Receptionist' => ['view listings'],
        // External audiences: identity-based self-service, not permissions.
        'Owner' => [],
        'Client' => [],
        'Editor' => [],
    ];

    foreach ($matrix as $roleName => $expected) {
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $held = $role->permissions->pluck('name')->all();

        foreach ($expected as $permission) {
            expect($held)->toContain($permission);
        }
        foreach (['view listings', 'manage listings', 'publish listings'] as $permission) {
            if (! in_array($permission, $expected, true)) {
                expect($held)->not->toContain($permission);
            }
        }
    }
});

// ── Policy ──────────────────────────────────────────────────────────────────

it('maps the policy through the Gate', function () {
    seed([RoleAndPermissionSeeder::class, ModuleSeeder::class]);

    expect(Gate::getPolicyFor(PropertyListing::class))->toBeInstanceOf(ListingPolicy::class);
});

it('lets a permitted user pass the policy gate for a same-workspace listing and denies foreign rows', function () {
    seed([RoleAndPermissionSeeder::class, ModuleSeeder::class]);

    $workspace = Workspace::factory()->create();
    $manager = User::factory()->create();
    joinWorkspace($manager, $workspace, 'Branch Manager');

    $listing = policyListing($workspace, OwnerProfile::factory()->active()->create(['workspace_id' => $workspace->id]));
    // UD-01: the manager is provisioned on the listing's branch so the
    // staff permission path passes the branch gate (deny-by-default for
    // the unassigned).
    $listing->branch_id !== null && $manager->branches()->attach($listing->branch_id);

    $policy = new ListingPolicy;

    // Permission checks resolve against the Spatie team (workspace) context.
    app(PermissionRegistrar::class)->setPermissionsTeamId($workspace->id);

    // Permission checks resolve against the listing's own workspace.
    expect($policy->view($manager, $listing, $workspace))->toBeTrue()
        ->and($policy->manage($manager, $listing, $workspace))->toBeTrue()
        ->and($policy->publish($manager, $listing, $workspace))->toBeTrue();

    // A foreign workspace's listing is never visible — the policy denies
    // regardless of the actor's permissions (the controller 404s on it).
    $foreign = createWorkspace('elsewhere', 'Elsewhere');
    $foreignListing = policyListing($foreign, OwnerProfile::factory()->active()->create(['workspace_id' => $foreign->id]));

    expect($policy->view($manager, $foreignListing, $workspace))->toBeFalse()
        ->and($policy->manage($manager, $foreignListing, $workspace))->toBeFalse()
        ->and($policy->publish($manager, $foreignListing, $workspace))->toBeFalse();

    // Without any workspace resolution (central context) nothing passes.
    expect($policy->view($manager, $listing, null))->toBeFalse();
});

it('lets an owner read their own listing through profile ownership — no permission involved', function () {
    seed([RoleAndPermissionSeeder::class, ModuleSeeder::class]);

    $workspace = Workspace::factory()->create();
    $ownerUser = User::factory()->create();
    joinWorkspace($ownerUser, $workspace, 'Owner');
    $profile = OwnerProfile::factory()->active()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $ownerUser->id,
    ]);

    $listing = policyListing($workspace, $profile);
    $policy = new ListingPolicy;

    // Identity-based self-service (R1/R2 pattern): no listings permission,
    // yet the owner reads their own offer.
    expect($ownerUser->can('view listings'))->toBeFalse()
        ->and($policy->viewOwn($ownerUser, $listing, $workspace))->toBeTrue();

    // Another owner's listing stays invisible even in the same workspace.
    $otherOwner = User::factory()->create();
    joinWorkspace($otherOwner, $workspace, 'Owner');
    $otherListing = policyListing($workspace, OwnerProfile::factory()->active()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $otherOwner->id,
    ]));

    expect($policy->viewOwn($ownerUser, $otherListing, $workspace))->toBeFalse();

    // A soft-deleted profile loses the self-service read (AD-07).
    $profile->delete();
    expect($policy->viewOwn($ownerUser, $listing, $workspace))->toBeFalse();
});

/**
 * A minimal listing row wired to an owner profile + workspace (policy
 * tests do not need the full lifecycle stack — the FK columns only need
 * to point at consistent, same-workspace rows).
 */
function policyListing(Workspace $workspace, OwnerProfile $profile): PropertyListing
{
    $property = Property::factory()->create([
        'workspace_id' => $workspace->id,
        'branch_id' => Branch::factory()->create(['workspace_id' => $workspace->id])->id,
        'property_type_id' => PropertyType::factory()->create()->id,
        'island_id' => Island::factory()->create()->id,
        'created_by_user_id' => $profile->user_id,
    ]);

    return PropertyListing::factory()->create([
        'workspace_id' => $workspace->id,
        'property_id' => $property->id,
        'property_unit_id' => PropertyUnit::factory()->create([
            'workspace_id' => $workspace->id,
            'property_id' => $property->id,
        ])->id,
        'owner_profile_id' => $profile->id,
        'branch_id' => $property->branch_id,
        'listing_reference' => 'LST-XX-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
        'created_by_user_id' => $profile->user_id,
    ]);
}
