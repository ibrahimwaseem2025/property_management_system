<?php

declare(strict_types=1);

use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;

/**
 * Phase 2 — mandatory MFA for administrative roles.
 *
 * The kit already ships TOTP 2FA (Fortify twoFactorAuthentication + the
 * Profile-page setup flow) and a `require_2fa_for_admins` platform setting —
 * but until this phase nothing enforced it. Enforcement: when the setting is
 * on, any administrative identity (platform super admin, workspace Admin,
 * workspace Branch Manager) without a *confirmed* TOTP setup is held at the
 * profile page until they finish enabling 2FA. Everyone else is unaffected.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->workspace = createWorkspace('h4r', 'Housing_4_Raajje');
    AppSetting::current()->update(['require_2fa_for_admins' => true]);
});

/**
 * Mark a user as having a confirmed TOTP device (the enforcement check reads
 * `two_factor_confirmed_at`; the setup flow itself is Fortify's and is
 * covered by the kit's own TwoFactorAuthenticationTest).
 */
function confirmTwoFactor(User $user): void
{
    $user->forceFill(['two_factor_confirmed_at' => now()])->save();
}

it('holds an Admin without confirmed 2FA at the profile page', function () {
    $admin = User::factory()->create();
    joinWorkspace($admin, $this->workspace, 'Admin');

    $this->actingAs($admin)
        ->get(workspaceUrl($this->workspace, '/dashboard'))
        ->assertRedirect('/profile');
});

it('lets an Admin with confirmed 2FA through', function () {
    $admin = User::factory()->create();
    joinWorkspace($admin, $this->workspace, 'Admin');
    confirmTwoFactor($admin);

    $this->actingAs($admin)
        ->get(workspaceUrl($this->workspace, '/dashboard'))
        ->assertOk();
});

it('holds a Branch Manager without confirmed 2FA as well', function () {
    $manager = User::factory()->create();
    joinWorkspace($manager, $this->workspace, 'Branch Manager');

    $this->actingAs($manager)
        ->get(workspaceUrl($this->workspace, '/dashboard'))
        ->assertRedirect('/profile');
});

it('does not require MFA from Receptionist, Staff, Owner or Client roles', function () {
    foreach (['Receptionist', 'Staff', 'Owner', 'Client'] as $role) {
        $user = User::factory()->create();
        joinWorkspace($user, $this->workspace, $role);

        $this->actingAs($user)
            ->get(workspaceUrl($this->workspace, '/dashboard'))
            ->assertOk();
    }
});

it('holds a platform super admin without confirmed 2FA too', function () {
    $super = makeSuperAdmin(User::factory()->create());

    $this->actingAs($super)
        ->get(workspaceUrl($this->workspace, '/dashboard'))
        ->assertRedirect('/profile');
});

it('enforcement is off when the platform setting is off', function () {
    AppSetting::current()->update(['require_2fa_for_admins' => false]);

    $admin = User::factory()->create();
    joinWorkspace($admin, $this->workspace, 'Admin');

    $this->actingAs($admin)
        ->get(workspaceUrl($this->workspace, '/dashboard'))
        ->assertOk();
});

it('keeps the profile, password-confirmation and 2FA endpoints reachable while held', function () {
    $admin = User::factory()->create();
    joinWorkspace($admin, $this->workspace, 'Admin');

    $this->actingAs($admin)
        ->get('/profile')
        ->assertOk();

    $this->actingAs($admin)
        ->get('/user/confirm-password')
        ->assertOk();

    // The 2FA setup endpoints Fortify registers on the profile page.
    $this->actingAs($admin)
        ->post('/user/two-factor-authentication')
        ->assertRedirect();
});

it('does not intercept guests — the auth gate stays first', function () {
    $this->get(workspaceUrl($this->workspace, '/dashboard'))->assertRedirect('/login');
});

it('treats an enabled-but-unconfirmed 2FA secret as not verified', function () {
    $admin = User::factory()->create();
    joinWorkspace($admin, $this->workspace, 'Admin');
    // Secret generated (enable flow started) but never confirmed with a code.
    $admin->forceFill(['two_factor_secret' => encrypt(str_repeat('A', 32))])->save();

    $this->actingAs($admin)
        ->get(workspaceUrl($this->workspace, '/dashboard'))
        ->assertRedirect('/profile');
});
