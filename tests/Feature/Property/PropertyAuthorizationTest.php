<?php

declare(strict_types=1);

use App\Domains\Access\Models\Role;
use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Modules\Models\Module;
use App\Domains\Modules\Services\ModuleRegistry;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Policies\PropertyPolicy;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\seed;

/**
 * Phase R2 — module registration and the permission matrix for the
 * `properties` module: files capability on, `property` +
 * `property_registration` morph aliases, config fallback, and the
 * view/manage/verify permission grants (Admin + Branch Manager full;
 * Staff/Specialist provisioned with view+manage+verify per the specialist
 * dashboard spec; Receptionist view-only; Owner/Client none — their portal
 * access is identity-based self-service, not permissions).
 */
beforeEach(function () {
    config(['workspaces.default_workspace_slug' => 'default']);
});

it('registers the properties module with the files capability on', function () {
    seed(ModuleSeeder::class);

    $registry = app(ModuleRegistry::class);
    expect($registry->isEnabled('properties'))->toBeTrue();

    $module = Module::query()->where('key', 'properties')->sole();
    expect($module->morph_alias)->toBe('property')
        ->and($module->capabilities)->toMatchArray(['files' => true, 'log' => true]);
});

it('falls back to config/properties.php before the module row exists', function () {
    // No ModuleSeeder ran: the registry falls back to the config default.
    expect(app(ModuleRegistry::class)->isEnabled('properties'))
        ->toBe((bool) config('properties.enabled', true));
});

it('aliases property and property_registration in the morph map', function () {
    expect(Relation::getMorphedModel('property'))->toBe(Property::class)
        ->and(Property::query()->getModel()->getMorphClass())->toBe('property')
        ->and(Relation::getMorphedModel('property_registration'))->toBe(PropertyRegistration::class)
        ->and(PropertyRegistration::query()->getModel()->getMorphClass())->toBe('property_registration');
});

it('provisions the three property permissions per the access matrix', function () {
    seed(RoleAndPermissionSeeder::class);

    $matrix = [
        'Admin' => ['view properties', 'manage properties', 'verify properties'],
        'Branch Manager' => ['view properties', 'manage properties', 'verify properties'],
        'Staff' => ['view properties', 'manage properties', 'verify properties'],
        'Receptionist' => ['view properties'],
        'Owner' => [],
        'Client' => [],
    ];

    foreach ($matrix as $roleName => $expected) {
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $held = $role->permissions->pluck('name')->all();

        foreach ($expected as $permission) {
            expect($held)->toContain($permission);
        }
        foreach (['view properties', 'manage properties', 'verify properties'] as $permission) {
            if (! in_array($permission, $expected, true)) {
                expect($held)->not->toContain($permission);
            }
        }
    }
});

it('lets a permitted user pass the policy gate for a same-workspace property and 404s foreign rows', function () {
    seed([RoleAndPermissionSeeder::class, ModuleSeeder::class]);

    $workspace = Workspace::factory()->create();
    $manager = User::factory()->create();
    joinWorkspace($manager, $workspace, 'Branch Manager');

    $propertyBranch = Branch::factory()->createOne(['workspace_id' => $workspace->id]);
    $manager->branches()->attach($propertyBranch->id);

    $property = Property::factory()->create([
        'workspace_id' => $workspace->id,
        'branch_id' => $propertyBranch->id,
        'property_type_id' => PropertyType::factory()->create()->id,
        'island_id' => Island::factory()->create()->id,
        'created_by_user_id' => $manager->id,
    ]);

    $policy = new PropertyPolicy;

    // Permission checks resolve against the Spatie team (workspace) context.
    app(PermissionRegistrar::class)->setPermissionsTeamId($workspace->id);

    expect($policy->view($manager, $property, $workspace))->toBeTrue()
        ->and($policy->manage($manager, $property, $workspace))->toBeTrue()
        ->and($policy->verify($manager, $property, $workspace))->toBeTrue();

    // A foreign workspace's property is never visible — the policy denies
    // regardless of the actor's permissions (the controller 404s on it).
    $foreign = createWorkspace('elsewhere', 'Elsewhere');
    $foreignProperty = Property::factory()->create([
        'workspace_id' => $foreign->id,
        'branch_id' => Branch::factory()->create(['workspace_id' => $foreign->id])->id,
        'property_type_id' => $property->property_type_id,
        'island_id' => $property->island_id,
        'created_by_user_id' => $manager->id,
    ]);

    expect($policy->view($manager, $foreignProperty, $workspace))->toBeFalse()
        ->and($policy->manage($manager, $foreignProperty, $workspace))->toBeFalse();
});
