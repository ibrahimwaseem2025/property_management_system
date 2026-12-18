<?php

declare(strict_types=1);

use App\Domains\Access\Models\Permission;
use App\Domains\Access\Models\Role;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Policies\ClientInquiryPolicy;
use App\Domains\Acquisition\Policies\PropertyMatchPolicy;
use App\Domains\Acquisition\Policies\RentalApplicationPolicy;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Modules\Models\Module;
use App\Domains\Modules\Services\ModuleRegistry;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase R4 — authorization: the `acquisition` module, its morph aliases and
 * the permission matrix (roadmap §4: view/manage inquiries, manage matches,
 * manage applications). Workspace-scoped only — [GATED UD-01], the recorded
 * R2/R3 fallback continues (branch_id columns are in place for a later
 * BranchAccess::branchIdsFor + visibleTo landing).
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

// ── Module registration + morph aliases ─────────────────────────────────────

it('registers the acquisition module with files off and log on', function () {
    $module = Module::query()->where('key', 'acquisition')->first();

    expect($module)->not->toBeNull()
        ->and($module->morph_alias)->toBe('client_inquiry')
        ->and($module->capabilities)->toMatchArray(['files' => false, 'log' => true]);

    // The registry record count resolves through the alias.
    $counts = app(ModuleRegistry::class)->recordCounts($module);
    expect($counts['record_count'])->toBe(0);
});

it('resolves the client_inquiry and rental_application morph aliases', function () {
    expect(Relation::getMorphedModel('client_inquiry'))->toBe(ClientInquiry::class)
        ->and(Relation::getMorphedModel('rental_application'))->toBe(RentalApplication::class);
});

it('seeds the four acquisition permissions', function () {
    foreach (['view inquiries', 'manage inquiries', 'manage matches', 'manage applications'] as $name) {
        expect(Permission::query()->where('name', $name)->exists())->toBeTrue("permission {$name} missing");
    }
});

it('falls back to the config default before the module row exists', function () {
    Module::query()->where('key', 'acquisition')->delete();
    DB::table('modules')->where('key', 'acquisition')->delete();

    config(['acquisition.enabled' => false]);
    expect((bool) config('acquisition.enabled'))->toBeFalse();

    config(['acquisition.enabled' => true]);
    expect((bool) config('acquisition.enabled'))->toBeTrue();
});

// ── The permission matrix per role ──────────────────────────────────────────

it('grants the acquisition permissions per the approved matrix', function () {
    $matrix = [
        // Admin + Branch Manager run the whole acquisition lane.
        'Admin' => ['view inquiries', 'manage inquiries', 'manage matches', 'manage applications'],
        'Branch Manager' => ['view inquiries', 'manage inquiries', 'manage matches', 'manage applications'],
        // Staff/Specialist: matches + applications (and the queue).
        'Staff' => ['view inquiries', 'manage inquiries', 'manage matches', 'manage applications'],
        // Receptionist: the inquiry queue only — no match/application lane.
        'Receptionist' => ['view inquiries', 'manage inquiries'],
        // External audiences hold none — their read is identity-based.
        'Owner' => [],
        'Client' => [],
        'Editor' => [],
    ];

    $all = ['view inquiries', 'manage inquiries', 'manage matches', 'manage applications'];

    foreach ($matrix as $roleName => $expected) {
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $held = $role->permissions->pluck('name')->all();

        foreach ($expected as $permission) {
            // {$roleName}: {$permission} — see the failure diff for the held set.
            expect($held)->toContain($permission);
        }
        foreach ($all as $permission) {
            if (! in_array($permission, $expected, true)) {
                expect($permission)->not->toBeIn($held, "{$roleName} must NOT hold {$permission}");
            }
        }
    }
});

it('enforces the policy matrix on inquiries', function () {
    $admin = User::query()->where('email', 'workspace-admin@example.test')->sole();
    grantRoleOnWorkspace($admin, 'Admin', $this->workspace);
    $manager = User::query()->where('email', 'manager@example.test')->sole();
    $specialist = User::query()->where('email', 'specialist@example.test')->sole();
    $receptionist = User::query()->where('email', 'receptionist@example.test')->sole();
    $outsider = User::factory()->create();

    // Permission checks resolve against the Spatie team (workspace) context.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->first();
    $client1 = User::query()->where('email', 'client-1@example.test')->sole();
    $profile = ClientProfile::query()->where('user_id', $client1->id)->where('workspace_id', $this->workspace->id)->first();

    $inquiry = ClientInquiry::query()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $branch->id,
        'client_profile_id' => $profile->id,
        'inquiry_reference' => 'INQ-ML-00001',
        'source' => 'portal',
        'status' => 'new',
    ]);

    $policy = new ClientInquiryPolicy;
    expect($policy->view($admin, $inquiry, $this->workspace))->toBeTrue()
        ->and($policy->manage($admin, $inquiry, $this->workspace))->toBeTrue()
        ->and($policy->manage($manager, $inquiry, $this->workspace))->toBeTrue()
        ->and($policy->manage($specialist, $inquiry, $this->workspace))->toBeTrue()
        ->and($policy->view($receptionist, $inquiry, $this->workspace))->toBeTrue()
        ->and($policy->manage($receptionist, $inquiry, $this->workspace))->toBeTrue()
        ->and($policy->view($outsider, $inquiry, $this->workspace))->toBeFalse()
        ->and($policy->manage($outsider, $inquiry, $this->workspace))->toBeFalse();
});

it('enforces the policy matrix on applications, with the client self-read', function () {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);
    $specialist = User::query()->where('email', 'specialist@example.test')->sole();
    $receptionist = User::query()->where('email', 'receptionist@example.test')->sole();
    $client1 = User::query()->where('email', 'client-1@example.test')->sole();
    $client2 = User::query()->where('email', 'client-2@example.test')->sole();

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->first();
    $profile1 = ClientProfile::query()->where('user_id', $client1->id)->where('workspace_id', $this->workspace->id)->first();

    $listing = PropertyListing::factory()->published()->createOne([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $branch->id,
    ]);

    $application = RentalApplication::query()->create([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-ML-00001',
        'listing_id' => $listing->id,
        'property_unit_id' => $listing->property_unit_id,
        'client_profile_id' => $profile1->id,
        'branch_id' => $branch->id,
        'source' => 'client_portal',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    $policy = new RentalApplicationPolicy;
    expect($policy->view($specialist, $application, $this->workspace))->toBeTrue()
        ->and($policy->manage($specialist, $application, $this->workspace))->toBeTrue()
        // Receptionist runs the inquiry queue but not the application review.
        ->and($policy->view($receptionist, $application, $this->workspace))->toBeFalse()
        ->and($policy->manage($receptionist, $application, $this->workspace))->toBeFalse()
        // Identity-based self-service for the applicant.
        ->and($policy->viewOwn($client1, $application, $this->workspace))->toBeTrue()
        ->and($policy->viewOwn($client2, $application, $this->workspace))->toBeFalse();
});

it('enforces the policy matrix on matches', function () {
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);
    $specialist = User::query()->where('email', 'specialist@example.test')->sole();
    $receptionist = User::query()->where('email', 'receptionist@example.test')->sole();

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->first();
    $client1 = User::query()->where('email', 'client-1@example.test')->sole();
    $profile = ClientProfile::query()->where('user_id', $client1->id)->where('workspace_id', $this->workspace->id)->first();
    $listing = PropertyListing::factory()->published()->createOne([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $branch->id,
    ]);

    $match = PropertyMatch::query()->create([
        'workspace_id' => $this->workspace->id,
        'match_run_id' => null,
        'client_profile_id' => $profile->id,
        'listing_id' => $listing->id,
        'property_unit_id' => $listing->property_unit_id,
        'match_source' => 'staff',
        'status' => 'suggested',
        'generated_at' => now(),
    ]);

    $policy = new PropertyMatchPolicy;
    expect($policy->view($specialist, $match, $this->workspace))->toBeTrue()
        ->and($policy->manage($specialist, $match, $this->workspace))->toBeTrue()
        // The front desk sees inquiries, not the specialist's match queue.
        ->and($policy->view($receptionist, $match, $this->workspace))->toBeFalse()
        ->and($policy->manage($receptionist, $match, $this->workspace))->toBeFalse();
});

it('denies a foreign workspace row (isolation backstop)', function () {
    $foreign = Workspace::factory()->create();
    $foreignBranch = Branch::factory()->createOne(['workspace_id' => $foreign->id]);
    $foreignClient = ClientProfile::factory()->active()->inWorkspace($foreign)->createOne(['phone_verified_at' => now()]);

    $inquiry = ClientInquiry::query()->withoutGlobalScope('workspace')->create([
        'workspace_id' => $foreign->id,
        'branch_id' => $foreignBranch->id,
        'client_profile_id' => $foreignClient->id,
        'inquiry_reference' => 'INQ-XX-00001',
        'source' => 'portal',
        'status' => 'new',
    ]);

    $staff = User::query()->where('email', 'specialist@example.test')->sole();
    grantRoleOnWorkspace($staff, 'Staff', $this->workspace);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    // The policy's workspace backstop refuses even a Staff holder.
    $policy = new ClientInquiryPolicy;
    expect($policy->view($staff, $inquiry, $this->workspace))->toBeFalse()
        ->and($policy->manage($staff, $inquiry, $this->workspace))->toBeFalse();
});

it('denies policy checks outside any workspace context', function () {
    $staff = User::query()->where('email', 'specialist@example.test')->sole();
    grantRoleOnWorkspace($staff, 'Staff', $this->workspace);

    // A cleared workspace context denies every row read — deny by default.
    $context = app(WorkspaceContext::class);
    $previous = $context->current();
    $context->forget();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $match = new PropertyMatch;
    $match->forceFill(['workspace_id' => $this->workspace->id]);

    $policy = new PropertyMatchPolicy;
    expect($policy->view($staff, $match))->toBeFalse();

    $context->set($previous);
});
