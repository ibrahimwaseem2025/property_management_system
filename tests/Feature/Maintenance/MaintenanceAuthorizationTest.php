<?php

use App\Domains\Maintenance\Exceptions\MaintenanceReporterNotAllowed;
use App\Domains\Maintenance\Policies\MaintenanceRequestPolicy;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The BR-76-style role matrix for the maintenance module (assignment's
 * R8 permission set): `view maintenance` (Admin/Branch Manager/Staff +
 * Receptionist read), `manage maintenance` (Admin/Branch Manager/Staff),
 * `record maintenance costs` (the same operational lane, Manager approves
 * via four-eyes). Portal submission is identity-based — Owner/Client hold
 * NO maintenance permission.
 */
beforeEach(function () {
    Notification::fake();

    // The fixture seeds the permission vocabulary and grants the Staff /
    // Branch Manager roles itself (the R7 authorization-suite pattern) —
    // re-seeding here would clone team-scoped role rows and poison the
    // hasPermissionTo lookups.
    $this->ctx = maintenanceContext();
    $this->workspace = $this->ctx['workspace'];

    $this->receptionist = User::factory()->create();
    grantRoleOnWorkspace($this->receptionist, 'Receptionist', $this->workspace);
    $this->ctx['branch']->users()->syncWithoutDetaching([$this->receptionist->id]);

    // Permission checks resolve against the workspace team from here on.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $this->lifecycle = app(MaintenanceLifecycle::class);
});

it('grants view/manage/costs to Admin, Branch Manager and Staff', function () {
    $staff = $this->ctx['staff'];
    $manager = $this->ctx['manager'];

    foreach (['view maintenance', 'manage maintenance', 'record maintenance costs'] as $permission) {
        expect($staff->hasPermissionTo($permission))->toBeTrue()
            ->and($manager->hasPermissionTo($permission))->toBeTrue();
    }
});

it('gives the Receptionist read-only maintenance access', function () {
    expect($this->receptionist->hasPermissionTo('view maintenance'))->toBeTrue()
        ->and($this->receptionist->hasPermissionTo('manage maintenance'))->toBeFalse()
        ->and($this->receptionist->hasPermissionTo('record maintenance costs'))->toBeFalse();
});

it('gives Owner and Client portal roles NO maintenance permissions (identity-based self-service)', function () {
    $ownerRole = Role::query()->where('name', 'Owner')->first();
    $clientRole = Role::query()->where('name', 'Client')->first();

    foreach (['view maintenance', 'manage maintenance', 'record maintenance costs'] as $permission) {
        expect($ownerRole->hasPermissionTo($permission))->toBeFalse()
            ->and($clientRole->hasPermissionTo($permission))->toBeFalse();
    }
});

it('lets the identity-based portal walk run WITHOUT any maintenance permission (BR-80)', function () {
    // The client and owner hold no permissions; the lifecycle walks are
    // identity-gated (active lease / current ownership), not permission-
    // gated — the portal reports and reads its own rows.
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());

    expect($request->refresh()->reported_by_user_id)->toBe($this->ctx['client']->user->id)
        ->and($this->ctx['client']->user->hasPermissionTo('view maintenance'))->toBeFalse()
        // The client audience still sees its own public timeline.
        ->and($request->updatesFor('client'))->toBeEmpty(); // no updates yet, and access itself is identity-based
});

it('refuses a portal user with no relationship to the property (BR-80)', function () {
    $strangerClient = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    expect(fn () => $this->lifecycle->submit($this->ctx['property'], $strangerClient->user, maintenanceRequestAttrs()))
        ->toThrow(MaintenanceReporterNotAllowed::class);
});

it('scopes policy visibility per audience: staff see branch work, portal sees own rows', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());

    // Staff policy surface: the workspace's branch rows are visible to the
    // branch's staff, and the policy denies cross-workspace reads.
    $policy = new MaintenanceRequestPolicy;

    expect($policy->view($this->ctx['staff'], $request))->toBeTrue()
        ->and($policy->manage($this->ctx['staff'], $request))->toBeTrue()
        ->and($policy->manage($this->receptionist, $request))->toBeFalse()
        // The client's identity-based self-service view.
        ->and($policy->viewOwn($this->ctx['client']->user, $request))->toBeTrue()
        // A stranger (even a portal profile in the same workspace) is not
        // a party of this request.
        ->and($policy->viewOwn($this->ctx['ownerProfile']->user, $request))->toBeTrue() // the owner IS a party (their property)
        ->and($policy->view($this->receptionist, $request))->toBeTrue();
});

it('denies cross-workspace staff reads (404-style, deny by default)', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());

    $foreignWorkspace = createWorkspace('foreign-'.strtolower((string) Str::random(6)));
    $foreignStaff = User::factory()->create();
    joinWorkspace($foreignStaff, $foreignWorkspace, 'Staff');
    app(PermissionRegistrar::class)->setPermissionsTeamId($foreignWorkspace->id);

    $policy = new MaintenanceRequestPolicy;
    expect($policy->view($foreignStaff, $request))->toBeFalse();
});
