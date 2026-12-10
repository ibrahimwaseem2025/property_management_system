<?php

declare(strict_types=1);

use App\Domains\Access\Models\Role;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceMembership;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Phase 2 — Housing_4_Raajje role mapping onto the kit's workspace-scoped
 * RBAC (Spatie teams). The kit ships three role templates (Admin, Editor,
 * User); Phase 2 adds the organisational roles the housing company needs and
 * pins each one's permission matrix. The role rows are team-agnostic
 * templates; assignments carry the workspace id (see RoleAndPermissionSeeder).
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
});

it('seeds the Housing_4_Raajje role set', function () {
    foreach (['Admin', 'Editor', 'User', 'Branch Manager', 'Staff', 'Receptionist', 'Owner', 'Client'] as $name) {
        expect(Role::query()->where('name', $name)->exists())->toBeTrue("Role [{$name}] missing");
    }
});

it('gives the System Administrator (Admin) the full owner and client permission set', function () {
    $admin = Role::query()->where('name', 'Admin')->first();

    foreach ([
        'view owner profiles',
        'manage owner profiles',
        'view owner sensitive data',
        'view client profiles',
        'manage client profiles',
    ] as $permission) {
        expect($admin->hasPermissionTo($permission))->toBeTrue("Admin lacks [{$permission}]");
    }
});

it('gives the Branch Manager operational permissions including sensitive owner data', function () {
    $role = Role::query()->where('name', 'Branch Manager')->first();

    foreach ([
        'view dashboard', 'manage profile',
        'manage branches',
        'view owner profiles', 'manage owner profiles', 'view owner sensitive data',
        'view client profiles', 'manage client profiles',
    ] as $permission) {
        expect($role->hasPermissionTo($permission))->toBeTrue("Branch Manager lacks [{$permission}]");
    }

    // Administrative platform actions stay out of reach.
    expect($role->hasPermissionTo('manage workspace users'))->toBeFalse();
    expect($role->hasPermissionTo('manage workspace settings'))->toBeFalse();
});

it('lets Staff manage clients but never see sensitive owner data', function () {
    $role = Role::query()->where('name', 'Staff')->first();

    foreach (['view dashboard', 'manage profile', 'view owner profiles', 'view client profiles', 'manage client profiles'] as $permission) {
        expect($role->hasPermissionTo($permission))->toBeTrue("Staff lacks [{$permission}]");
    }

    expect($role->hasPermissionTo('view owner sensitive data'))->toBeFalse();
    expect($role->hasPermissionTo('manage owner profiles'))->toBeFalse();
    expect($role->hasPermissionTo('manage branches'))->toBeFalse();
});

it('gives the Receptionist front-desk permissions without owner administration', function () {
    $role = Role::query()->where('name', 'Receptionist')->first();

    foreach (['view dashboard', 'manage profile', 'view owner profiles', 'view client profiles', 'manage client profiles'] as $permission) {
        expect($role->hasPermissionTo($permission))->toBeTrue("Receptionist lacks [{$permission}]");
    }

    expect($role->hasPermissionTo('manage owner profiles'))->toBeFalse();
    expect($role->hasPermissionTo('view owner sensitive data'))->toBeFalse();
    expect($role->hasPermissionTo('manage branches'))->toBeFalse();
});

it('keeps external Owner and Client roles self-service only', function () {
    foreach (['Owner', 'Client'] as $name) {
        $role = Role::query()->where('name', $name)->first();

        expect($role->hasPermissionTo('view dashboard'))->toBeTrue("{$name} lacks dashboard view");
        expect($role->hasPermissionTo('manage profile'))->toBeTrue("{$name} lacks own profile management");
        expect($role->hasPermissionTo('view owner profiles'))->toBeFalse("{$name} must not see owner lists");
        expect($role->hasPermissionTo('view client profiles'))->toBeFalse("{$name} must not see client lists");
        expect($role->hasPermissionTo('manage branches'))->toBeFalse();
        expect($role->hasPermissionTo('manage workspace users'))->toBeFalse();
    }
});

it('exposes the housing roles as workspace-assignable', function () {
    $assignable = WorkspaceMembership::assignableRoles();

    foreach (['Admin', 'Editor', 'User', 'Branch Manager', 'Staff', 'Receptionist', 'Owner', 'Client'] as $name) {
        expect($assignable)->toContain($name);
    }
});

it('provisions staff roles through WorkspaceMembership like any other role', function () {
    $user = User::factory()->create();
    $workspace = createWorkspace('h4r', 'Housing_4_Raajje');

    joinWorkspace($user, $workspace, 'Branch Manager');

    // Role rows are team-agnostic templates (team_id null); the WORKSPACE
    // scope lives on the assignment — model_has_roles.team_id.
    $template = Role::query()->where('name', 'Branch Manager')->firstOrFail();

    $assignment = DB::table(config('permission.table_names.model_has_roles'))
        ->where('role_id', $template->id)
        ->where(config('permission.column_names.team_foreign_key'), $workspace->id)
        ->where('model_id', $user->id)
        ->where('model_type', $user->getMorphClass())
        ->first();

    expect($assignment)->not->toBeNull();
});

it('defaults the mandatory-MFA platform setting to off', function () {
    expect(AppSetting::current()->require_2fa_for_admins)->toBeFalse();
});
