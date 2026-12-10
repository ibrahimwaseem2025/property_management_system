<?php

declare(strict_types=1);

use App\Domains\Modules\Models\Module;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;

/**
 * Phase 2 — Client Profile workflows. Clients are the housing company's
 * tenants / renters: front-desk staff (Receptionist) and property staff
 * (Staff) manage them, external clients edit their own profile. Viewing
 * client profiles needs `view client profiles`; the profile itself carries
 * demographics, contact info, rental budget and preferences.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->workspace = createWorkspace('h4r', 'Housing_4_Raajje');
    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');
});

function makeClient(array $profileAttributes = [], bool $withProfile = true): array
{
    $user = User::factory()->create();
    joinWorkspace($user, test()->workspace, 'Client');

    $profile = null;
    if ($withProfile) {
        $profile = ClientProfile::factory()->for($user)->create($profileAttributes);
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
    [$owner, $ownerProfile] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->workspace, 'Owner');
        $profile = OwnerProfile::factory()->for($user)->create();

        return [$user, $profile];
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

it('lets the Receptionist create a profile for a workspace member with the Client role', function () {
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

it('rejects a second client profile for the same user', function () {
    [$client, $profile] = makeClient();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/clients'), ['user_id' => $client->id])
        ->assertSessionHasErrors('user_id');

    expect(ClientProfile::query()->count())->toBe(1);
});

// ── Viewing ──────────────────────────────────────────────────────────────────

it('shows the client profile to Staff', function () {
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
            ->where('client.preferred_islands', 'Malé, Hulhumalé')
            // Staff holds `manage client profiles` (front-office mandate) —
            // the same permission "lets Staff update a client profile"
            // exercises below. Only Owner/Client external roles are capped.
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

it('404s a client profile whose user is not a member of the active workspace', function () {
    [$client, $profile] = makeClient();

    $other = createWorkspace('elsewhere-holding');
    $outsider = User::factory()->create();
    joinWorkspace($outsider, $other, 'Admin');

    $this->actingAs($outsider)
        ->get(workspaceUrl($other, "/clients/{$profile->id}"))
        ->assertNotFound();
});

// ── Editing + validation ─────────────────────────────────────────────────────

it('lets Staff update a client profile', function () {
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
        ->and($profile->preferred_islands)->toBe('Villingili');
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

it('forbids an owner role from editing a client profile', function () {
    [$client, $profile] = makeClient();
    [$owner] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->workspace, 'Owner');
        OwnerProfile::factory()->for($user)->create();

        return [$user];
    })();

    $this->actingAs($owner)
        ->put(workspaceUrl($this->workspace, "/clients/{$profile->id}"), ['notes' => 'hacked'])
        ->assertForbidden();

    expect($profile->fresh()->notes)->not->toBe('hacked');
});

it('removes the client profile row when the client user is deleted', function () {
    [$client, $profile] = makeClient();

    $client->delete();

    expect(ClientProfile::query()->whereKey($profile->id)->count())->toBe(0);
});
