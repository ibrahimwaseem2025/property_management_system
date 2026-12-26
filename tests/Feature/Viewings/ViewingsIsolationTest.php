<?php

declare(strict_types=1);

use App\Domains\Access\Models\Permission;
use App\Domains\Access\Models\Role;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Modules\Models\Module;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Policies\ViewingPolicy;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase R5 — authorization: `manage viewings` + `record viewing feedback`
 * extend the acquisition module (no separate module row); the BAC matrix
 * makes the Receptionist schedule-only (completion/feedback denied), and
 * the owner reads ONLY the anonymised aggregates (identity-based).
 */
beforeEach(function () {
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

    $this->workspace = Workspace::query()
        ->where('slug', (string) config('workspaces.default_workspace_slug', 'default'))
        ->sole();
});

it('seeds the two viewing permissions without a separate module row', function () {
    foreach (['manage viewings', 'record viewing feedback'] as $name) {
        expect(Permission::query()->where('name', $name)->exists())->toBeTrue("permission {$name} missing");
    }

    // Viewings extend `acquisition` — no dedicated module row.
    expect(Module::query()->where('key', 'viewings')->exists())->toBeFalse();
});

it('grants the viewing permissions per the approved matrix', function () {
    $matrix = [
        'Admin' => ['manage viewings', 'record viewing feedback'],
        'Branch Manager' => ['manage viewings', 'record viewing feedback'],
        'Staff' => ['manage viewings', 'record viewing feedback'],
        // The front desk schedules; completion + feedback stay specialist.
        'Receptionist' => ['manage viewings'],
        'Owner' => [],
        'Client' => [],
    ];

    foreach ($matrix as $roleName => $expected) {
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $held = $role->permissions->pluck('name')->all();

        foreach ($expected as $permission) {
            expect($held)->toContain($permission);
        }
        foreach (['manage viewings', 'record viewing feedback'] as $permission) {
            if (! in_array($permission, $expected, true)) {
                expect($permission)->not->toBeIn($held);
            }
        }
    }
});

it('keeps the receptionist schedule-only (completion/feedback denied — BAC matrix)', function () {
    $receptionist = User::query()->where('email', 'receptionist@example.test')->sole();
    grantRoleOnWorkspace($receptionist, 'Receptionist', $this->workspace);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->first();
    // [GATED UD-01] the branch gate rides every staff permission path —
    // the front desk is assigned to the viewing's branch here.
    $receptionist->branches()->syncWithoutDetaching([$branch->id]);
    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $listing = PropertyListing::factory()->forUnit($unit)->published()->createOne();
    $client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    $viewing = Viewing::query()->create([
        'workspace_id' => $this->workspace->id,
        'listing_id' => $listing->id,
        'property_id' => $listing->property_id,
        'property_unit_id' => $listing->property_unit_id,
        'client_profile_id' => $client->id,
        'branch_id' => $branch->id,
        'staff_user_id' => User::factory()->create()->id,
        'viewing_reference' => 'VW-ML-00001',
        'scheduled_at' => now()->addDay(),
        'status' => 'scheduled',
    ]);

    $policy = new ViewingPolicy;
    expect($policy->view($receptionist, $viewing, $this->workspace))->toBeTrue()
        // Schedule / reschedule / cancel: allowed.
        ->and($policy->manage($receptionist, $viewing, $this->workspace))->toBeTrue()
        // Completion and feedback: denied for the front desk.
        ->and($policy->complete($receptionist, $viewing, $this->workspace))->toBeFalse()
        ->and($policy->recordFeedback($receptionist, $viewing, $this->workspace))->toBeFalse();
});

it('allows staff completion and feedback but not the bare owner', function () {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);
    $specialist = User::query()->where('email', 'specialist@example.test')->sole();
    $owner = User::query()->where('email', 'owner-a@example.test')->sole();

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->first();
    // [GATED UD-01] the specialist must be assigned to the viewing's branch.
    $specialist->branches()->syncWithoutDetaching([$branch->id]);
    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $listing = PropertyListing::factory()->forUnit($unit)->published()->createOne();
    $client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    $viewing = Viewing::query()->create([
        'workspace_id' => $this->workspace->id,
        'listing_id' => $listing->id,
        'property_id' => $listing->property_id,
        'property_unit_id' => $listing->property_unit_id,
        'client_profile_id' => $client->id,
        'branch_id' => $branch->id,
        'staff_user_id' => $specialist->id,
        'viewing_reference' => 'VW-ML-00002',
        'scheduled_at' => now()->addDay(),
        'status' => 'scheduled',
    ]);

    $policy = new ViewingPolicy;
    expect($policy->complete($specialist, $viewing, $this->workspace))->toBeTrue()
        ->and($policy->recordFeedback($specialist, $viewing, $this->workspace))->toBeTrue()
        // The owner's read is identity-based AGGREGATES (OwnerInsightsQuery),
        // never the raw viewing rows.
        ->and($policy->view($owner, $viewing, $this->workspace))->toBeFalse()
        ->and($policy->manage($owner, $viewing, $this->workspace))->toBeFalse();
});

it('resolves the viewing morph alias for the activity log subjects', function () {
    expect(Relation::getMorphedModel('viewing'))->toBe(Viewing::class);
});
