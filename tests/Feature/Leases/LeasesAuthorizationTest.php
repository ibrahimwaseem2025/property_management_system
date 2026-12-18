<?php

declare(strict_types=1);

use App\Domains\Access\Models\Permission;
use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Policies\LeaseDocumentPolicy;
use App\Domains\Leases\Policies\LeasePolicy;
use App\Domains\Leases\Policies\LeaseSignaturePolicy;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Modules\Models\Module;
use App\Domains\Modules\Services\ModuleRegistry;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase R6 — authorization: the `leases` module (morph alias `lease`, files
 * capability ON — the lease owns its contract tree via file_items), the
 * permission matrix (view/manage/approve leases) and the owner/client
 * self-service policy: own lease, own signature row only.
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

it('registers the leases module with the files capability on', function () {
    $module = Module::query()->where('key', 'leases')->sole();

    expect($module->morph_alias)->toBe('lease')
        ->and($module->capabilities)->toMatchArray(['files' => true, 'log' => true])
        // The lease resolves as a FileOwner through the alias.
        ->and(Relation::getMorphedModel('lease'))->toBe(Lease::class)
        ->and(in_array(Lease::class, config('files.allowed_owner_types'), true))->toBeTrue()
        ->and(app(ModuleRegistry::class)->recordCounts($module)['record_count'])->toBe(0);
});

it('seeds the three lease permissions', function () {
    foreach (['view leases', 'manage leases', 'approve leases'] as $name) {
        expect(Permission::query()->where('name', $name)->exists())->toBeTrue("permission {$name} missing");
    }
});

it('grants the lease permissions per the approved matrix', function () {
    $all = ['view leases', 'manage leases', 'approve leases'];
    $matrix = [
        'workspace-admin@example.test' => ['Admin', $all],
        'manager@example.test' => ['Branch Manager', $all],
        'specialist@example.test' => ['Staff', ['view leases', 'manage leases']],
        'receptionist@example.test' => ['Receptionist', ['view leases']],
    ];

    foreach ($matrix as $email => [$role, $granted]) {
        $user = User::query()->where('email', $email)->firstOr(fn () => User::factory()->create(['email' => $email]));
        grantRoleOnWorkspace($user, $role, $this->workspace);
    }

    // Per-workspace role assignments resolve against the Spatie team
    // context — the helper clears it after attaching, so re-point it.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    foreach ($matrix as $email => [$role, $granted]) {
        $user = User::query()->where('email', $email)->sole();

        foreach ($all as $permission) {
            expect($user->can($permission))->toBe(in_array($permission, $granted, true), "{$email} × {$permission}");
        }
    }

    // External audiences hold none — signing is identity-based self-service.
    $owner = User::query()->where('email', 'owner-a@example.test')->sole();
    $client = User::query()->where('email', 'client-1@example.test')->sole();
    foreach ($all as $permission) {
        expect($owner->can($permission))->toBeFalse()
            ->and($client->can($permission))->toBeFalse();
    }
});

it('enforces the lease policy matrix with party self-service', function () {
    $admin = User::query()->where('email', 'workspace-admin@example.test')->sole();
    grantRoleOnWorkspace($admin, 'Admin', $this->workspace);
    $manager = User::query()->where('email', 'manager@example.test')->sole();
    grantRoleOnWorkspace($manager, 'Branch Manager', $this->workspace);
    $specialist = User::query()->where('email', 'specialist@example.test')->sole();
    grantRoleOnWorkspace($specialist, 'Staff', $this->workspace);
    $receptionist = User::query()->where('email', 'receptionist@example.test')->sole();
    grantRoleOnWorkspace($receptionist, 'Receptionist', $this->workspace);
    $ownerUser = User::query()->where('email', 'owner-a@example.test')->sole();
    $clientUser = User::query()->where('email', 'client-1@example.test')->sole();
    $otherClient = User::query()->where('email', 'client-2@example.test')->sole();
    $outsider = User::factory()->create();

    // Permission checks resolve against the Spatie team (workspace) context.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->where('slug', 'male')->sole();
    // The lease must carry owner-a's OWN profile for the self-service
    // identity checks (the factory's owner fallback picks whoever owns
    // the property stack, not necessarily owner-a).
    $ownerProfile = OwnerProfile::query()->where('user_id', $ownerUser->id)->where('workspace_id', $this->workspace->id)->sole();
    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $listing = PropertyListing::factory()->forUnit($unit)->published()->createOne(['owner_profile_id' => $ownerProfile->id]);
    $clientProfile = ClientProfile::query()->where('user_id', $clientUser->id)->where('workspace_id', $this->workspace->id)->sole();

    $lease = Lease::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_reference' => 'LSE-ML-00001',
        'property_id' => $property->id,
        'property_unit_id' => $unit->id,
        'owner_profile_id' => $ownerProfile->id,
        'client_profile_id' => $clientProfile->id,
        'branch_id' => $branch->id,
        'executing_staff_user_id' => $specialist->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addYear()->toDateString(),
        'duration_months' => 12,
        'monthly_rent' => '15000.00',
        'currency_code' => 'MVR',
        'payment_frequency' => 'monthly',
        'status' => 'draft',
    ]);

    $policy = new LeasePolicy;
    expect($policy->view($admin, $lease, $this->workspace))->toBeTrue()
        ->and($policy->manage($manager, $lease, $this->workspace))->toBeTrue()
        ->and($policy->manage($specialist, $lease, $this->workspace))->toBeTrue()
        ->and($policy->approve($manager, $lease, $this->workspace))->toBeTrue()
        ->and($policy->approve($specialist, $lease, $this->workspace))->toBeFalse()
        ->and($policy->view($receptionist, $lease, $this->workspace))->toBeTrue()
        ->and($policy->manage($receptionist, $lease, $this->workspace))->toBeFalse()
        ->and($policy->approve($receptionist, $lease, $this->workspace))->toBeFalse()
        // Identity-based self-service: the parties READ their own lease and
        // may sign their own row — never anyone else's.
        ->and($policy->viewOwn($ownerUser, $lease, $this->workspace))->toBeTrue()
        ->and($policy->viewOwn($clientUser, $lease, $this->workspace))->toBeTrue()
        ->and($policy->viewOwn($otherClient, $lease, $this->workspace))->toBeFalse()
        ->and($policy->sign($ownerUser, $lease, $this->workspace))->toBeTrue()
        ->and($policy->sign($clientUser, $lease, $this->workspace))->toBeTrue()
        ->and($policy->sign($otherClient, $lease, $this->workspace))->toBeFalse()
        ->and($policy->view($outsider, $lease, $this->workspace))->toBeFalse();
});

it('binds signature-row policies to the own row (own lease, own signature only)', function () {
    $clientUser = User::query()->where('email', 'client-1@example.test')->sole();
    $specialist = User::query()->where('email', 'specialist@example.test')->sole();
    grantRoleOnWorkspace($specialist, 'Staff', $this->workspace);

    // Staff permission checks resolve against the Spatie team context.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->where('slug', 'male')->sole();
    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $listing = PropertyListing::factory()->forUnit($unit)->published()->createOne();
    $clientProfile = ClientProfile::query()->where('user_id', $clientUser->id)->where('workspace_id', $this->workspace->id)->sole();

    $lease = Lease::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_reference' => 'LSE-ML-00002',
        'property_id' => $property->id,
        'property_unit_id' => $unit->id,
        'owner_profile_id' => $listing->owner_profile_id,
        'client_profile_id' => $clientProfile->id,
        'branch_id' => $branch->id,
        'executing_staff_user_id' => $specialist->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addYear()->toDateString(),
        'duration_months' => 12,
        'monthly_rent' => '15000.00',
        'currency_code' => 'MVR',
        'payment_frequency' => 'monthly',
        'status' => 'awaiting_signatures',
    ]);

    $document = LeaseDocument::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $lease->id,
        'document_version' => 1,
        'document_type' => 'contract',
        'terms_snapshot' => ['monthly_rent' => '15000.00'],
        'is_final' => false,
        'created_by_user_id' => $specialist->id,
    ]);

    $signature = LeaseSignature::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $lease->id,
        'lease_document_id' => $document->id,
        'signer_user_id' => $clientUser->id,
        'client_profile_id' => $clientProfile->id,
        'signer_role' => 'client',
        'status' => 'pending',
    ]);

    $signaturePolicy = new LeaseSignaturePolicy;
    expect($signaturePolicy->sign($clientUser, $signature, $this->workspace))->toBeTrue()
        ->and($signaturePolicy->sign($specialist, $signature, $this->workspace))->toBeFalse()
        ->and($signaturePolicy->view($clientUser, $signature, $this->workspace))->toBeTrue()
        ->and($signaturePolicy->view($specialist, $signature, $this->workspace))->toBeTrue();

    $documentPolicy = new LeaseDocumentPolicy;
    expect($documentPolicy->view($clientUser, $document, $this->workspace))->toBeTrue()
        ->and($documentPolicy->view($specialist, $document, $this->workspace))->toBeTrue();
});

it('denies a foreign workspace lease (isolation backstop)', function () {
    $foreign = Workspace::factory()->create();
    $lease = new Lease;
    $lease->forceFill(['workspace_id' => $foreign->id]);

    $specialist = User::query()->where('email', 'specialist@example.test')->sole();
    grantRoleOnWorkspace($specialist, 'Staff', $this->workspace);

    $policy = new LeasePolicy;
    expect($policy->view($specialist, $lease, $this->workspace))->toBeFalse()
        ->and($policy->manage($specialist, $lease, $this->workspace))->toBeFalse();
});
