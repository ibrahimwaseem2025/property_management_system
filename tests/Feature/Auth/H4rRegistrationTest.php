<?php

declare(strict_types=1);

use App\Domains\Notifications\Notifications\VerifyEmailNotification;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase 2 — registration workflows for the housing company's audiences:
 * external Property Owners and Clients self-register (choosing their account
 * type), while staff accounts are always administrator-provisioned — there is
 * no self-registration path into a staff role.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    Workspace::firstOrCreate(
        ['slug' => config('workspaces.default_workspace_slug', 'default')],
        ['name' => 'Housing_4_Raajje', 'status' => 'active'],
    );
    $this->defaultWorkspace = Workspace::where('slug', config('workspaces.default_workspace_slug', 'default'))->first();
});

function signup(array $overrides = []): TestResponse
{
    return test()->post('/register', [
        'first_name' => 'Mariya',
        'last_name' => 'Naseem',
        'email' => 'mariya@example.mv',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        ...$overrides,
    ]);
}

it('registers a property owner with the Owner role and an owner profile', function () {
    signup(['email' => 'owner@example.mv', 'account_type' => 'owner'])
        ->assertRedirect('/email/verify');

    $user = User::query()->where('email', 'owner@example.mv')->firstOrFail();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->defaultWorkspace->id);
    expect($user->hasRole('Owner'))->toBeTrue();

    // Phase R1: the profile is a workspace-scoped row stamped with the
    // workspace the account joined (defaults), status pending until verified.
    $profile = OwnerProfile::query()->where('user_id', $user->id)->first();
    expect($profile)->not->toBeNull()
        ->and($profile->workspace_id)->toBe($this->defaultWorkspace->id)
        ->and($profile->status->value)->toBe('pending')
        ->and($profile->payout_method)->toBe('bank_transfer');
});

it('registers a client with the Client role and a client profile', function () {
    signup(['email' => 'client@example.mv', 'account_type' => 'client'])
        ->assertRedirect('/email/verify');

    $user = User::query()->where('email', 'client@example.mv')->firstOrFail();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->defaultWorkspace->id);
    expect($user->hasRole('Client'))->toBeTrue();

    $profile = ClientProfile::query()->where('user_id', $user->id)->first();
    expect($profile)->not->toBeNull()
        ->and($profile->workspace_id)->toBe($this->defaultWorkspace->id)
        ->and($profile->currency)->toBe('MVR')
        ->and($profile->furnished)->toBe('any');
});

it('keeps the legacy default behaviour when no account type is posted', function () {
    Notification::fake();
    signup(['email' => 'classic@example.mv']);

    $user = User::query()->where('email', 'classic@example.mv')->firstOrFail();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->defaultWorkspace->id);
    expect($user->hasRole('User'))->toBeTrue()
        ->and($user->hasRole('Owner'))->toBeFalse();

    expect(OwnerProfile::query()->count())->toBe(0)
        ->and(ClientProfile::query()->count())->toBe(0);
});

it('rejects staff-sounding account types — staff accounts are admin-provisioned only', function () {
    signup(['email' => 'selfstaff@example.mv', 'account_type' => 'branch_manager'])
        ->assertSessionHasErrors('account_type');

    expect(User::query()->where('email', 'selfstaff@example.mv')->exists())->toBeFalse();
});

it('rejects unknown account types', function () {
    signup(['email' => 'bogus@example.mv', 'account_type' => 'superhero'])
        ->assertSessionHasErrors('account_type');

    expect(User::query()->where('email', 'bogus@example.mv')->exists())->toBeFalse();
});

it('still sends the email-verification flow to a registered owner', function () {
    Notification::fake();

    signup(['email' => 'verifyme@example.mv', 'account_type' => 'owner'])
        ->assertRedirect('/email/verify');

    $user = User::query()->where('email', 'verifyme@example.mv')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();

    Notification::assertSentTo($user, VerifyEmailNotification::class);
});

it('provisions staff accounts with the new roles through the admin attach endpoint', function () {
    // Staff accounts are created by an administrator: a user is created (or
    // exists) and a workspace admin attaches them with staff roles.
    $admin = User::factory()->create();
    makeSuperAdmin($admin);

    $newStaff = User::factory()->create();

    $this->actingAs($admin)
        ->post(route('admin.users.workspaces.attach', ['user' => $newStaff->id]), [
            'workspace_ids' => [$this->defaultWorkspace->id],
            'roles' => ['Branch Manager', 'Staff'],
            'notify' => false,
        ])
        ->assertRedirect();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->defaultWorkspace->id);
    expect($newStaff->hasRole('Branch Manager'))->toBeTrue()
        ->and($newStaff->hasRole('Staff'))->toBeTrue()
        ->and($newStaff->belongsToWorkspace($this->defaultWorkspace))->toBeTrue();
});

it('lets the platform default role setting use the new roles for legacy signups', function () {
    AppSetting::current()->update(['default_role' => 'Client']);

    signup(['email' => 'defaultrole@example.mv']);

    $user = User::query()->where('email', 'defaultrole@example.mv')->firstOrFail();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->defaultWorkspace->id);
    expect($user->hasRole('Client'))->toBeTrue();
});
