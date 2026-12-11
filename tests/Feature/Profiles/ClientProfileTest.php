<?php

declare(strict_types=1);

use App\Domains\Geography\Models\Country;
use App\Domains\Modules\Models\Module;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Users\Models\User;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R1 — Client Profile workflows, re-expressed for the hardened,
 * workspace-scoped schema (AD-02/03/05/07). Same breaking changes as the
 * owner profiles (§14.3): workspace-scoped rows, RESTRICT user FK, soft
 * delete, identity via the registry, verify/block lifecycle endpoints.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->workspace = createWorkspace('h4r', 'Housing_4_Raajje');
    $this->other = createWorkspace('elsewhere-holding', 'Elsewhere Holding');
    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');
    $this->vault = app(IdentityVault::class);
});

function makeClient(array $profileAttributes = [], bool $withProfile = true): array
{
    $user = User::factory()->create();
    joinWorkspace($user, test()->workspace, 'Client');

    $profile = null;
    if ($withProfile) {
        $profile = ClientProfile::factory()->for($user)->create([
            'workspace_id' => test()->workspace->id,
            ...$profileAttributes,
        ]);
    }

    return [$user, $profile];
}

// ── Listing ──────────────────────────────────────────────────────────────────

it('requires authentication to list clients', function () {
    $this->get(workspaceUrl($this->workspace, '/clients'))->assertRedirect('/login');
});

it('lists clients for the Receptionist', function () {
    [$client, $profile] = makeClient();
    $receptionist = User::factory()->create();
    joinWorkspace($receptionist, $this->workspace, 'Receptionist');

    $this->actingAs($receptionist)
        ->get(workspaceUrl($this->workspace, '/clients'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Profiles/Clients/Index')
            ->has('clients.data', 1)
            ->where('clients.data.0.profile_id', $profile->id)
            ->where('clients.data.0.status', 'pending')
            ->where('can_manage', true));
});

it('forbids listing clients to members without the view permission', function () {
    makeClient();
    $member = User::factory()->create();
    joinWorkspace($member, $this->workspace, 'User');

    $this->actingAs($member)
        ->get(workspaceUrl($this->workspace, '/clients'))
        ->assertForbidden();
});

it('keeps clients invisible to external Owner accounts', function () {
    makeClient();
    [$owner] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->workspace, 'Owner');
        OwnerProfile::factory()->for($user)->create(['workspace_id' => $this->workspace->id]);

        return [$user];
    })();

    $this->actingAs($owner)
        ->get(workspaceUrl($this->workspace, '/clients'))
        ->assertForbidden();
});

it('404s client routes when the module is disabled', function () {
    Module::query()->where('key', 'client_profile')->update(['enabled' => false]);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/clients'))
        ->assertNotFound();
});

// ── Creating ─────────────────────────────────────────────────────────────────

it('lets the Receptionist create a workspace-scoped profile for a member with the Client role', function () {
    [$client] = makeClient(withProfile: false);
    $receptionist = User::factory()->create();
    joinWorkspace($receptionist, $this->workspace, 'Receptionist');

    $this->actingAs($receptionist)
        ->post(workspaceUrl($this->workspace, '/clients'), [
            'user_id' => $client->id,
            'phone' => '+960 700-0000',
            'nationality' => 'Maldivian',
        ])
        ->assertRedirect();

    $profile = ClientProfile::query()->where('user_id', $client->id)->firstOrFail();
    expect($profile->phone)->toBe('+960 700-0000')
        ->and($profile->nationality)->toBe('Maldivian')
        ->and($profile->workspace_id)->toBe($this->workspace->id)
        ->and($profile->status->value)->toBe('pending')
        ->and($profile->currency)->toBe('MVR')
        ->and($profile->furnished)->toBe('any');
});

it('rejects creating a client profile for a member without the Client role', function () {
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/clients'), ['user_id' => $staff->id])
        ->assertSessionHasErrors('user_id');

    expect(ClientProfile::query()->count())->toBe(0);
});

it('rejects a second client profile for the same user in the same workspace', function () {
    [$client, $profile] = makeClient();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/clients'), ['user_id' => $client->id])
        ->assertSessionHasErrors('user_id');

    expect(ClientProfile::query()->count())->toBe(1);
});

// ── Viewing ──────────────────────────────────────────────────────────────────

it('shows the client profile to Staff with preferences and status', function () {
    [$client, $profile] = makeClient([
        'max_rent_budget' => 15000.50,
        'preferred_islands' => 'Malé, Hulhumalé',
    ]);

    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($staff)
        ->get(workspaceUrl($this->workspace, "/clients/{$profile->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Profiles/Clients/Show')
            ->where('client.user.id', $client->id)
            ->where('client.max_rent_budget', '15000.50')
            ->where('client.status', 'pending')
            ->where('can_manage', true));
});

it('lets the client view and edit their own profile', function () {
    [$client, $profile] = makeClient(['household_size' => 2]);

    $this->actingAs($client)
        ->get(workspaceUrl($this->workspace, "/clients/{$profile->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('is_self', true)
            ->where('can_manage', true));

    $this->actingAs($client)
        ->put(workspaceUrl($this->workspace, "/clients/{$profile->id}"), [
            'household_size' => 4,
            'max_rent_budget' => '18000',
            'furnished' => 'furnished',
        ])
        ->assertRedirect();

    $profile->refresh();
    expect($profile->household_size)->toBe(4)
        ->and((float) $profile->max_rent_budget)->toBe(18000.0)
        ->and($profile->furnished)->toBe('furnished');
});

it('forbids a client from viewing another client\'s profile', function () {
    [$clientA] = makeClient();
    [$clientB, $profileB] = makeClient();

    $this->actingAs($clientA)
        ->get(workspaceUrl($this->workspace, "/clients/{$profileB->id}"))
        ->assertForbidden();
});

it('404s a client profile that belongs to another workspace — even for its member', function () {
    [$client, $profile] = makeClient();

    $outsider = User::factory()->create();
    joinWorkspace($outsider, $this->other, 'Admin');

    $this->actingAs($outsider)
        ->get(workspaceUrl($this->other, "/clients/{$profile->id}"))
        ->assertNotFound();
});

// ── Editing + validation ─────────────────────────────────────────────────────

it('lets Staff update a client profile and record the managed-by relationship', function () {
    [$client, $profile] = makeClient();
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'Staff');

    $this->actingAs($staff)
        ->put(workspaceUrl($this->workspace, "/clients/{$profile->id}"), [
            'phone' => '+960 700-1111',
            'nationality' => 'Maldivian',
            'preferred_islands' => 'Villingili',
        ])
        ->assertRedirect();

    $profile->refresh();
    expect($profile->phone)->toBe('+960 700-1111')
        ->and($profile->preferred_islands)->toBe('Villingili')
        // AR-33: the staff member who manages the client relationship.
        ->and($profile->managed_by_user_id)->toBe($staff->id);
});

it('links client nationality to the geography countries table', function () {
    [$client, $profile] = makeClient();
    $country = Country::factory()->create(['iso_code' => 'MV', 'name' => 'Maldives']);

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/clients/{$profile->id}"), [
            'nationality_country_id' => $country->id,
        ])
        ->assertRedirect();

    expect($profile->fresh()->nationalityCountry->is($country))->toBeTrue();
});

it('validates client profile input ranges and enums', function () {
    [$client, $profile] = makeClient();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/clients/{$profile->id}"), [
            'max_rent_budget' => '-5',
            'currency' => 'MVRX',
            'furnished' => 'sometimes',
            'household_size' => 0,
            'max_bedrooms' => 25,
            'date_of_birth' => '2030-01-01',
        ])
        ->assertSessionHasErrors(['max_rent_budget', 'currency', 'furnished', 'household_size', 'max_bedrooms', 'date_of_birth']);
});

it('routes client ID document edits into the identity registry (BR-16 enforced)', function () {
    [$client, $profile] = makeClient();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/clients/{$profile->id}"), [
            'id_type' => 'national_id',
            'id_number' => 'A4455667',
        ])
        ->assertRedirect();

    expect($profile->fresh()->identityRegistry->id_number)->toBe('A4455667');

    // A second client with the same document → rejected.
    [$other, $otherProfile] = makeClient();

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/clients/{$otherProfile->id}"), ['id_number' => 'A4455667'])
        ->assertSessionHasErrors('id_number');
});

it('forbids an owner role from editing a client profile', function () {
    [$client, $profile] = makeClient();
    [$owner] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->workspace, 'Owner');
        OwnerProfile::factory()->for($user)->create(['workspace_id' => $this->workspace->id]);

        return [$user];
    })();

    $this->actingAs($owner)
        ->put(workspaceUrl($this->workspace, "/clients/{$profile->id}"), ['notes' => 'hacked'])
        ->assertForbidden();

    expect($profile->fresh()->notes)->not->toBe('hacked');
});

// ── Lifecycle: verify / block ────────────────────────────────────────────────

it('verifies a pending client profile', function () {
    [$client, $profile] = makeClient(['phone' => '+960 700-1234']);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/clients/{$profile->id}/verify"))
        ->assertRedirect();

    $profile->refresh();
    expect($profile->status->value)->toBe('active')
        ->and($profile->verified_at)->not->toBeNull()
        ->and($profile->verified_by_user_id)->toBe($this->admin->id);
});

it('blocks and unblocks a client profile', function () {
    [$client, $profile] = makeClient(['status' => 'active']);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/clients/{$profile->id}/block"), ['reason' => 'Payment abuse'])
        ->assertRedirect();

    expect($profile->fresh()->status->value)->toBe('blocked');

    // Unblock reactivates.
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/clients/{$profile->id}/verify"))
        ->assertRedirect();

    expect($profile->fresh()->status->value)->toBe('active');
});

it('rejects blocking an already-blocked client (illegal transition → 422)', function () {
    [$client, $profile] = makeClient(['status' => 'blocked']);

    $this->actingAs($this->admin)
        ->postJson(workspaceUrl($this->workspace, "/clients/{$profile->id}/block"))
        ->assertStatus(422);
});

// ── Workspace / FK invariants (database level) ───────────────────────────────

it('enforces UNIQUE(workspace_id, user_id) on client profiles at the database level', function () {
    [$client, $profile] = makeClient();

    expect(fn () => DB::table('client_profiles')->insert([
        'workspace_id' => $this->workspace->id,
        'user_id' => $client->id,
        'status' => 'pending',
        'furnished' => 'any',
        'currency' => 'MVR',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('restricts user deletion while a client profile references the user', function () {
    [$client, $profile] = makeClient();

    expect(fn () => $client->delete())->toThrow(QueryException::class);

    expect(ClientProfile::query()->whereKey($profile->id)->exists())->toBeTrue();
});

// ── Soft delete (AD-07) ──────────────────────────────────────────────────────

it('soft-deletes a client profile and hides it from surfaces', function () {
    [$client, $profile] = makeClient();

    $this->actingAs($this->admin)
        ->delete(workspaceUrl($this->workspace, "/clients/{$profile->id}"))
        ->assertRedirect();

    expect(ClientProfile::query()->whereKey($profile->id)->exists())->toBeFalse()
        ->and(ClientProfile::withTrashed()->whereKey($profile->id)->exists())->toBeTrue();

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, "/clients/{$profile->id}"))
        ->assertNotFound();
});
