<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Modules\Models\Module;
use App\Domains\Operations\Models\Activity;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R1 — Owner Profile workflows, re-expressed for the hardened,
 * workspace-scoped schema (AD-02/03/05/07).
 *
 * What changed from Phase 2 (breaking-change register §14.3):
 *  - Profiles are workspace-scoped rows (UNIQUE(workspace_id, user_id)); the
 *    cross-workspace guard is the profile's own workspace_id, not the user's
 *    membership. A user MAY hold profiles in several workspaces.
 *  - The identity document lives in the identity_registry (encrypted +
 *    blind-indexed); the profile references it. Duplicate documents within
 *    a workspace are rejected (BR-16); the same document across workspaces
 *    is allowed.
 *  - user_id is RESTRICT: profiles/history outlive account changes.
 *  - Profiles soft-delete (AD-07); lifecycle transitions go through named
 *    endpoints (verify/suspend) backed by the ProfileLifecycle service.
 *
 * Access model (unchanged):
 *  - List / view basic data: `view owner profiles` — or the owner themself.
 *  - Manage (create/edit/verify/suspend): `manage owner profiles` — or self.
 *  - Sensitive data: `view owner sensitive data` — or self. Absent (not
 *    masked) for everyone else; every reveal writes a `sensitive_access`
 *    audit entry.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->workspace = createWorkspace('h4r', 'Housing_4_Raajje');
    $this->other = createWorkspace('other-holding', 'Other Holding');
    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');
    $this->vault = app(IdentityVault::class);
});

// ── Helpers ──────────────────────────────────────────────────────────────────

/**
 * A workspace member holding the Owner role, with a profile scoped to THIS
 * workspace. AD-03: the same user may hold profiles in several workspaces.
 */
function makeOwner(array $profileAttributes = [], bool $withProfile = true): array
{
    $user = User::factory()->create();
    joinWorkspace($user, test()->workspace, 'Owner');

    $profile = null;
    if ($withProfile) {
        $profile = OwnerProfile::factory()->for($user)->create([
            'workspace_id' => test()->workspace->id,
            ...$profileAttributes,
        ]);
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
            ->where('owners.data.0.status', 'pending')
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

it('lists only the active workspace\'s profiles for a multi-workspace owner', function () {
    // The same user holds an Owner profile in TWO workspaces (AD-03).
    [$owner, $profile] = makeOwner();
    // The owner also holds the Owner role on the other workspace (AD-03).
    joinWorkspace($owner, $this->other, 'Owner');
    $secondProfile = OwnerProfile::factory()->for($owner)->create([
        'workspace_id' => $this->other->id,
    ]);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/owners'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('owners.data', 1)
            ->where('owners.data.0.profile_id', $profile->id));

    // And the other workspace only sees its own row.
    $otherAdmin = User::factory()->create();
    joinWorkspace($otherAdmin, $this->other, 'Admin');

    $this->actingAs($otherAdmin)
        ->get(workspaceUrl($this->other, '/owners'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('owners.data', 1)
            ->where('owners.data.0.profile_id', $secondProfile->id));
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

it('lets an admin create a workspace-scoped profile for a member with the Owner role', function () {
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
        ->and($profile->workspace_id)->toBe($this->workspace->id)
        ->and($profile->status->value)->toBe('pending')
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

it('rejects a second profile for the same owner in the same workspace (UNIQUE(workspace_id, user_id))', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/owners'), ['user_id' => $owner->id])
        ->assertSessionHasErrors('user_id');

    expect(OwnerProfile::query()->count())->toBe(1);
});

it('allows the same user to hold profiles in two workspaces (AD-03)', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/owners'), ['user_id' => $owner->id])
        ->assertSessionHasErrors('user_id'); // second profile in THIS workspace rejected

    // But the other workspace's admin can create one there once the user
    // holds the Owner role on that workspace too.
    joinWorkspace($owner, $this->other, 'Owner');
    $otherAdmin = User::factory()->create();
    joinWorkspace($otherAdmin, $this->other, 'Admin');

    $this->actingAs($otherAdmin)
        ->post(workspaceUrl($this->other, '/owners'), ['user_id' => $owner->id])
        ->assertRedirect();

    expect(OwnerProfile::query()->where('user_id', $owner->id)->count())->toBe(2);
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
    [$owner, $profile] = makeOwner(['bank_account_number' => '7700123456']);
    $profile->linkIdentity($this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345'));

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

it('writes a sensitive_access audit entry on reveal, never containing the number or hash', function () {
    [$owner, $profile] = makeOwner();
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');
    $profile->linkIdentity($registry);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertOk();

    $log = Activity::query()
        ->where('log_name', 'sensitive_access')
        ->where('subject_id', $profile->id)
        ->where('subject_type', 'owner_profile')
        ->latest()
        ->first();

    expect($log)->not->toBeNull()
        ->and(json_encode($log->properties))->not->toContain('A012345')
        ->and(json_encode($log->properties))->not->toContain($registry->getRawOriginal('id_hash'));
});

it('hides the sensitive payload from Staff while keeping basic fields visible', function () {
    [$owner, $profile] = makeOwner(['bank_account_number' => '7700123456', 'phone' => '+960 777-0000']);
    $profile->linkIdentity($this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345'));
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

it('lets the owner view their own profile including sensitive data', function () {
    [$owner, $profile] = makeOwner();
    $profile->linkIdentity($this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345'));

    $this->actingAs($owner)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('is_self', true)
            ->where('sensitive.id_number', 'A012345')
            ->where('can_view_sensitive', true)
            ->where('can_manage', true));
});

it('404s an owner profile that belongs to another workspace — even for its member', function () {
    // The profile is registered against THIS workspace; opening it through
    // the other workspace's URL must 404 by workspace_id, regardless of
    // membership.
    [$owner, $profile] = makeOwner();
    $outsider = User::factory()->create();
    joinWorkspace($outsider, $this->other, 'Admin');

    $this->actingAs($outsider)
        ->get(workspaceUrl($this->other, "/owners/{$profile->id}"))
        ->assertNotFound();
});

// ── Editing + identity write-through (BR-16) ─────────────────────────────────

it('lets an admin update the owner profile', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'phone' => '+960 777-9999',
            'island' => 'Hulhumalé',
            'payout_method' => 'cash',
        ])
        ->assertRedirect();

    $profile->refresh();
    expect($profile->phone)->toBe('+960 777-9999')
        ->and($profile->island)->toBe('Hulhumalé')
        ->and($profile->payout_method)->toBe('cash');
});

it('routes ID document edits into the encrypted identity registry', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'id_type' => 'passport',
            'id_number' => 'P1234567',
        ])
        ->assertRedirect();

    $profile->refresh();
    expect($profile->identityRegistry)->not->toBeNull()
        ->and($profile->identityRegistry->document_type)->toBe('passport')
        ->and($profile->identityRegistry->id_number)->toBe('P1234567')
        // Ciphertext at rest.
        ->and($profile->identityRegistry->getRawOriginal('id_number_encrypted'))->not->toContain('P1234567');
});

it('reuses the existing registry row when re-saving the same document', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), ['id_number' => 'P1234567'])
        ->assertRedirect();

    $registryId = $profile->fresh()->identity_registry_id;

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), ['id_number' => 'p 123 4567'])
        ->assertRedirect();

    expect($profile->fresh()->identity_registry_id)->toBe($registryId)
        ->and(DB::table('identity_registry')->count())->toBe(1);
});

it('rejects a document number already registered in the same workspace (BR-16)', function () {
    [, $existing] = makeOwner();
    $existing->linkIdentity($this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345'));

    [$other, $otherProfile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$otherProfile->id}"), ['id_number' => 'A012345'])
        ->assertSessionHasErrors('id_number');
});

it('allows the same document number in a different workspace', function () {
    [, $existing] = makeOwner();
    $existing->linkIdentity($this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345'));

    $otherAdmin = User::factory()->create();
    joinWorkspace($otherAdmin, $this->other, 'Admin');
    $otherUser = User::factory()->create();
    joinWorkspace($otherUser, $this->other, 'Owner');
    $otherProfile = OwnerProfile::factory()->for($otherUser)->create(['workspace_id' => $this->other->id]);

    $this->actingAs($otherAdmin)
        ->put(workspaceUrl($this->other, "/owners/{$otherProfile->id}"), ['id_number' => 'A012345'])
        ->assertRedirect();

    expect(DB::table('identity_registry')->count())->toBe(2);
});

it('encrypts the bank account number at rest', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'bank_account_number' => 'SECRET-999',
        ])
        ->assertRedirect();

    $raw = DB::table('owner_profiles')->where('id', $profile->id)->first();

    expect($raw->bank_account_number)->not->toBe('SECRET-999')
        ->and($raw->bank_account_number)->not->toContain('SECRET-999')
        ->and($profile->fresh()->bank_account_number)->toBe('SECRET-999');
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
    expect(json_encode($log->properties))->not->toContain('SECRET-999');
});

it('validates owner profile input', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/owners/{$profile->id}"), [
            'phone' => str_repeat('9', 31),
            'id_number' => str_repeat('A', 61),
            'id_type' => 'library_card',
            'payout_method' => 'carrier_pigeon',
        ])
        ->assertSessionHasErrors(['phone', 'id_number', 'id_type', 'payout_method']);
});

// ── Lifecycle: verify / suspend ──────────────────────────────────────────────

it('verifies a pending owner profile through the lifecycle service', function () {
    [$owner, $profile] = makeOwner(['phone' => '+960 777-1234']);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/owners/{$profile->id}/verify"))
        ->assertRedirect();

    $profile->refresh();
    expect($profile->status->value)->toBe('active')
        ->and($profile->verified_at)->not->toBeNull()
        ->and($profile->verified_by_user_id)->toBe($this->admin->id)
        ->and($profile->phone_verified_at)->not->toBeNull();
});

it('forbids lifecycle actions to roles without manage permission', function () {
    [$owner, $profile] = makeOwner();
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($staff)
        ->post(workspaceUrl($this->workspace, "/owners/{$profile->id}/verify"))
        ->assertForbidden();

    expect($profile->fresh()->status->value)->toBe('pending');
});

it('rejects verifying an already-active owner profile (illegal transition → 422)', function () {
    [$owner, $profile] = makeOwner(['status' => 'active']);

    $this->actingAs($this->admin)
        ->postJson(workspaceUrl($this->workspace, "/owners/{$profile->id}/verify"))
        ->assertStatus(422);
});

it('suspends and reinstates an owner profile', function () {
    [$owner, $profile] = makeOwner(['status' => 'active']);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/owners/{$profile->id}/suspend"), ['reason' => 'Contract dispute'])
        ->assertRedirect();

    expect($profile->fresh()->status->value)->toBe('suspended');

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/owners/{$profile->id}/verify"))
        ->assertRedirect();

    expect($profile->fresh()->status->value)->toBe('active');
});

it('404s lifecycle actions for a foreign workspace profile', function () {
    [$owner, $profile] = makeOwner();

    $outsider = User::factory()->create();
    joinWorkspace($outsider, $this->other, 'Admin');

    $this->actingAs($outsider)
        ->post(workspaceUrl($this->other, "/owners/{$profile->id}/verify"))
        ->assertNotFound();
});

// ── Workspace / FK invariants (database level) ───────────────────────────────

it('enforces UNIQUE(workspace_id, user_id) at the database level', function () {
    [$owner, $profile] = makeOwner();

    expect(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $this->workspace->id,
        'user_id' => $owner->id,
        'status' => 'pending',
        'payout_method' => 'bank_transfer',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('rejects a branch reference from another workspace (composite FK)', function () {
    [$owner, $profile] = makeOwner();

    $foreignBranch = Branch::factory()->create([
        'workspace_id' => $this->other->id,
    ]);

    expect(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $this->workspace->id,
        'user_id' => $owner->id,
        'branch_id' => $foreignBranch->id,
        'status' => 'pending',
        'payout_method' => 'bank_transfer',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('rejects a registry reference from another workspace (composite FK)', function () {
    [$owner] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->workspace, 'Owner');

        return [$user];
    })();

    $foreignRegistry = $this->vault->findOrCreate($this->other->id, 'national_id', 'P8800991');

    expect(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $this->workspace->id,
        'user_id' => $owner->id,
        'identity_registry_id' => $foreignRegistry->id,
        'status' => 'pending',
        'payout_method' => 'bank_transfer',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('restricts user deletion while a profile references the user (RESTRICT)', function () {
    [$owner, $profile] = makeOwner();

    expect(fn () => $owner->delete())->toThrow(QueryException::class);

    expect(OwnerProfile::query()->whereKey($profile->id)->exists())->toBeTrue();
});

// ── Soft delete (AD-07) ──────────────────────────────────────────────────────

it('soft-deletes a profile and hides it from the index and show surfaces', function () {
    [$owner, $profile] = makeOwner();

    $this->actingAs($this->admin)
        ->delete(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertRedirect();

    expect($profile->fresh()->status->value ?? null)->toBe('pending')
        ->and(OwnerProfile::query()->whereKey($profile->id)->exists())->toBeFalse()
        ->and(OwnerProfile::withTrashed()->whereKey($profile->id)->exists())->toBeTrue();

    // Index shows the member as profile-less again (so a new profile can be
    // created), and the show route 404s.
    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/owners'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('owners.data.0.profile_id', null));

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, "/owners/{$profile->id}"))
        ->assertNotFound();
});

it('blocks re-creating a profile while a soft-deleted row still occupies (workspace, user)', function () {
    [$owner, $profile] = makeOwner();
    $profile->delete();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/owners'), ['user_id' => $owner->id])
        ->assertSessionHasErrors('user_id');
});
