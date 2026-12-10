<?php

declare(strict_types=1);

use App\Domains\Modules\Models\Module;
use App\Domains\Operations\Models\Activity;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;

/**
 * Phase 2 — Owner Profile workflows and the privacy rules around them.
 *
 * Access model (mirrors the kit's permission conventions):
 *  - List / view basic data: `view owner profiles` (Admin, Branch Manager,
 *    Staff, Receptionist).
 *  - Manage (create for an Owner-role member, edit): `manage owner profiles`
 *    (Admin, Branch Manager) — or the owner themself.
 *  - Sensitive data (ID/passport + payout details): `view owner sensitive
 *    data` (Admin, Branch Manager) — or the owner themself. Everyone else
 *    gets the basic object without the sensitive payload at all.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->workspace = createWorkspace('h4r', 'Housing_4_Raajje');
    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');
});

// ── Helpers ──────────────────────────────────────────────────────────────────

/**
 * A workspace member holding the Owner role, optionally with a profile.
 */
function makeOwner(array $profileAttributes = [], bool $withProfile = true): array
{
    $user = User::factory()->create();
    joinWorkspace($user, test()->workspace, 'Owner');

    $profile = null;
    if ($withProfile) {
        $profile = OwnerProfile::factory()->for($user)->create($profileAttributes);
    }

    return [$user, $profile];
}

// ── Listing ──────────────────────────────────────────────────────────────────

it('requires authentication to list owners', function () {
    $this->get(workspaceUrl($this->workspace, '/owners'))->assertRedirect('/login');
});

it('lists owners for staff roles and reports profile status', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/owners'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Profiles/Owners/Index')
            ->has('owners.data', 1)
            ->where('owners.data.0.profile_id', $profile->id)
            ->where('can_manage', true));
});

it('shows an owner without a profile in the list so an admin can create one', function () {
    makeOwner(withProfile: false);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/owners'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('owners.data', 1)
            ->where('owners.data.0.profile_id', null));
});

it('forbids listing owners to members without the view permission', function () {
    [$member] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->workspace, 'User');

        return [$user];
    })();

    $this->actingAs($member)
        ->get(workspaceUrl($this->workspace, '/owners'))
        ->assertForbidden();
});

it('allows a super admin to list owners without membership', function () {
    makeOwner();
    $super = makeSuperAdmin(User::factory()->create());

    $this->actingAs($super)
        ->get(workspaceUrl($this->workspace, '/owners'))
        ->assertOk();
});

it('404s owner routes when the module is disabled', function () {
    Module::query()->where('key', 'owner_profile')->update(['enabled' => false]);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/owners'))
        ->assertNotFound();
});

// ── Creating ─────────────────────────────────────────────────────────────────

it('lets an admin create a profile for a workspace member with the Owner role', function () {
    [$owner] = makeOwner(withProfile: false);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/owners'), [
            'user_id' => $owner->id,
            'phone' => '+960 777-1234',
            'island' => 'Malé',
        ])
        ->assertRedirect();

    $profile = OwnerProfile::query()->where('user_id', $owner->id)->firstOrFail();
    expect($profile->phone)->toBe('+960 777-1234')
        ->and($profile->island)->toBe('Malé')
        ->and($profile->id_type)->toBe('national_id')
        ->and($profile->payout_method)->toBe('bank_transfer');
});

it('rejects creating a profile for a member without the Owner role', function () {
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/owners'), ['user_id' => $staff->id])
        ->assertSessionHasErrors('user_id');

    expect(OwnerProfile::query()->count())->toBe(0);
});

it('rejects creating a profile for a user who is not a workspace member', function () {
    $outsider = User::factory()->create();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/owners'), ['user_id' => $outsider->id])
        ->assertSessionHasErrors('user_id');
});

it('rejects a second profile for the same owner', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/owners'), ['user_id' => $owner->id])
        ->assertSessionHasErrors('user_id');

    expect(OwnerProfile::query()->count())->toBe(1);
});

it('forbids profile creation to roles without manage permission', function () {
    [$owner] = makeOwner(withProfile: false);
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($staff)
        ->post(workspaceUrl($this->workspace, '/owners'), ['user_id' => $owner->id])
        ->assertForbidden();

    expect(OwnerProfile::query()->count())->toBe(0);
});

// ── Viewing + sensitive-data protection ──────────────────────────────────────

it('shows the owner profile with the sensitive payload for an admin', function () {
    [$owner, $profile] = makeOwner([
        'id_number' => 'A012345',
        'bank_account_number' => '7700123456',
    ]);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Profiles/Owners/Show')
            ->where('owner.user.id', $owner->id)
            ->where('sensitive.id_number', 'A012345')
            ->where('sensitive.bank_account_number', '7700123456')
            ->where('can_view_sensitive', true)
            ->where('can_manage', true));
});

it('hides the sensitive payload from Staff while keeping basic fields visible', function () {
    [$owner, $profile] = makeOwner([
        'id_number' => 'A012345',
        'bank_account_number' => '7700123456',
        'phone' => '+960 777-0000',
    ]);
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($staff)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('owner.phone', '+960 777-0000')
            ->where('sensitive', null)
            ->where('can_view_sensitive', false)
            ->where('can_manage', false));
});

it('hides the sensitive payload from the Receptionist', function () {
    [$owner, $profile] = makeOwner(['id_number' => 'A012345']);
    $receptionist = User::factory()->create();
    joinWorkspace($receptionist, $this->workspace, 'Receptionist');

    $this->actingAs($receptionist)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('sensitive', null));
});

it('lets the owner view their own profile including sensitive data', function () {
    [$owner, $profile] = makeOwner(['id_number' => 'A012345']);

    $this->actingAs($owner)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('is_self', true)
            ->where('sensitive.id_number', 'A012345')
            ->where('can_view_sensitive', true)
            ->where('can_manage', true));
});

it('prevents a member without the view permission from opening an owner profile', function () {
    [$owner, $profile] = makeOwner();
    $member = User::factory()->create();
    joinWorkspace($member, $this->workspace, 'User');

    $this->actingAs($member)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertForbidden();
});

it('404s an owner profile whose user is not a member of the active workspace', function () {
    [$owner, $profile] = makeOwner();

    $other = createWorkspace('other-holding');
    $outsider = User::factory()->create();
    joinWorkspace($outsider, $other, 'Admin');

    // Same profile id through another workspace's URL — the user is not a
    // member there, so the profile must not leak.
    $this->actingAs($outsider)
        ->get(workspaceUrl($other, "/owners/{$profile->id}"))
        ->assertNotFound();
});

// ── Editing ──────────────────────────────────────────────────────────────────

it('lets an admin update the owner profile', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'phone' => '+960 777-9999',
            'island' => 'Hulhumalé',
            'id_type' => 'passport',
            'id_number' => 'P1234567',
            'payout_method' => 'cash',
        ])
        ->assertRedirect();

    $profile->refresh();
    expect($profile->phone)->toBe('+960 777-9999')
        ->and($profile->island)->toBe('Hulhumalé')
        ->and($profile->id_type)->toBe('passport')
        ->and($profile->id_number)->toBe('P1234567')
        ->and($profile->payout_method)->toBe('cash');
});

it('lets the owner edit their own profile', function () {
    [$owner, $profile] = makeOwner(['phone' => null]);

    $this->actingAs($owner)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'phone' => '+960 777-4321',
            'address' => 'Hithaffahi Magu, Malé',
        ])
        ->assertRedirect();

    expect($profile->fresh()->phone)->toBe('+960 777-4321');
});

it('forbids a staff member without manage permission from editing an owner profile', function () {
    [$owner, $profile] = makeOwner();
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($staff)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), ['phone' => 'hacked'])
        ->assertForbidden();

    expect($profile->fresh()->phone)->not->toBe('hacked');
});

it('forbids one owner from editing another owner\'s profile', function () {
    [$ownerA, $profileA] = makeOwner();
    [$ownerB, $profileB] = makeOwner();

    $this->actingAs($ownerA)
        ->put(workspaceUrl($this->workspace, "/owners/{$profileB->id}"), ['phone' => 'hacked'])
        ->assertForbidden();

    expect($profileB->fresh()->phone)->not->toBe('hacked');
});

it('validates owner profile input', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'phone' => str_repeat('9', 31),
            'id_number' => str_repeat('A', 61),
            'id_type' => 'library_card',
            'payout_method' => 'carrier_pigeon',
            'id_expiry_date' => 'not-a-date',
        ])
        ->assertSessionHasErrors(['phone', 'id_number', 'id_type', 'payout_method', 'id_expiry_date']);
});

it('enforces global uniqueness of the ID number across owners', function () {
    [, $existing] = makeOwner(['id_number' => 'A012345']);
    [$other, $otherProfile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$otherProfile->id}"), ['id_number' => 'A012345'])
        ->assertSessionHasErrors('id_number');
});

it('records an activity entry without leaking sensitive fields', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'phone' => '+960 777-8888',
            'bank_account_number' => 'SECRET-999',
        ])
        ->assertRedirect();

    $log = Activity::query()
        ->where('subject_type', 'owner_profile')
        ->where('subject_id', $profile->id)
        ->latest()
        ->first();

    expect($log)->not->toBeNull();
    // The bank account number must not appear anywhere in the audit trail.
    expect($log->properties->toArray())->not->toContain('SECRET-999');
    expect(json_encode($log->properties))->not->toContain('SECRET-999');
});

it('removes the profile row when the owner user is deleted', function () {
    [$owner, $profile] = makeOwner();

    $owner->delete();

    expect(OwnerProfile::query()->whereKey($profile->id)->count())->toBe(0);
});
