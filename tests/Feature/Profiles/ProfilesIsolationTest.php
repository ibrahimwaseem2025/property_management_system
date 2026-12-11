<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R1 — the workspace-isolation suite for the identity/profile layer.
 * Two workspaces, mirrored staff, every surface asserted from BOTH sides:
 * the composite FKs make cross-workspace references physically impossible,
 * and every lookup is workspace-scoped by the anchor pattern.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->branchA = createWorkspace('branch-a-holding', 'Holding A');
    $this->branchB = createWorkspace('branch-b-holding', 'Holding B');
    $this->vault = app(IdentityVault::class);
});

function staffOnBoth(): array
{
    $adminA = User::factory()->create();
    joinWorkspace($adminA, test()->branchA, 'Admin');
    $adminB = User::factory()->create();
    joinWorkspace($adminB, test()->branchB, 'Admin');

    return [$adminA, $adminB];
}

it('keeps owner and client profiles invisible across workspaces', function () {
    [$adminA, $adminB] = staffOnBoth();

    [$ownerA, $ownerProfileA] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->branchA, 'Owner');
        $profile = OwnerProfile::factory()->for($user)->create(['workspace_id' => $this->branchA->id]);

        return [$user, $profile];
    })();

    [$clientB, $clientProfileB] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->branchB, 'Client');
        $profile = ClientProfile::factory()->for($user)->create(['workspace_id' => $this->branchB->id]);

        return [$user, $profile];
    })();

    // Index: each admin only sees its own workspace's people.
    $this->actingAs($adminA)->get(workspaceUrl($this->branchA, '/owners'))
        ->assertOk()->assertInertia(fn ($page) => $page->has('owners.data', 1));
    $this->actingAs($adminA)->get(workspaceUrl($this->branchA, '/clients'))
        ->assertOk()->assertInertia(fn ($page) => $page->has('clients.data', 0));

    $this->actingAs($adminB)->get(workspaceUrl($this->branchB, '/clients'))
        ->assertOk()->assertInertia(fn ($page) => $page->has('clients.data', 1));
    $this->actingAs($adminB)->get(workspaceUrl($this->branchB, '/owners'))
        ->assertOk()->assertInertia(fn ($page) => $page->has('owners.data', 0));

    // Detail routes: the foreign profile id 404s through the other workspace.
    $this->actingAs($adminB)->get(workspaceUrl($this->branchB, "/owners/{$ownerProfileA->id}"))
        ->assertNotFound();
    $this->actingAs($adminA)->get(workspaceUrl($this->branchA, "/clients/{$clientProfileB->id}"))
        ->assertNotFound();

    // Mutations through the wrong workspace never land.
    $this->actingAs($adminB)->put(workspaceUrl($this->branchB, "/owners/{$ownerProfileA->id}"), ['phone' => 'hacked'])
        ->assertNotFound();
    expect($ownerProfileA->fresh()->phone)->not->toBe('hacked');
});

it('makes cross-workspace identity references physically impossible', function () {
    $registryA = $this->vault->findOrCreate($this->branchA->id, 'national_id', 'A012345');

    // An owner profile of workspace B cannot reference the registry row of A.
    $userB = User::factory()->create();
    expect(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $this->branchB->id, 'user_id' => $userB->id,
        'identity_registry_id' => $registryA->id, 'status' => 'pending',
        'payout_method' => 'bank_transfer', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Preferences follow the same rule through the profile composite FK.
    $profileB = ClientProfile::factory()->for($userB)->create(['workspace_id' => $this->branchB->id]);
    expect(fn () => DB::table('client_preferences')->insert([
        'workspace_id' => $this->branchA->id, 'client_profile_id' => $profileB->id,
        'is_default' => false, 'currency' => 'MVR', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('scopes identity find-or-create per workspace', function () {
    $here = $this->vault->findOrCreate($this->branchA->id, 'national_id', 'A012345');
    $there = $this->vault->findOrCreate($this->branchB->id, 'national_id', 'A012345');

    expect($here->isNot($there))->toBeTrue()
        ->and($here->workspace_id)->toBe($this->branchA->id)
        ->and($there->workspace_id)->toBe($this->branchB->id);
});

it('rejects branch references from a foreign workspace on profiles', function () {
    [$ownerA, $profileA] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->branchA, 'Owner');

        return [$user, OwnerProfile::factory()->for($user)->create(['workspace_id' => $this->branchA->id])];
    })();

    $foreignBranch = Branch::factory()->create(['workspace_id' => $this->branchB->id]);

    expect(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $this->branchA->id, 'user_id' => $ownerA->id,
        'branch_id' => $foreignBranch->id, 'status' => 'pending',
        'payout_method' => 'bank_transfer', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // Same-workspace branch attachment works.
    $ownBranch = Branch::factory()->create(['workspace_id' => $this->branchA->id]);
    $profileA->update(['branch_id' => $ownBranch->id]);

    expect($profileA->fresh()->branch_id)->toBe($ownBranch->id);
});

it('never leaks identity hashes or ciphertext into profile payloads', function () {
    [$adminA] = staffOnBoth();

    [$ownerA, $profileA] = (function () {
        $user = User::factory()->create();
        joinWorkspace($user, $this->branchA, 'Owner');
        $profile = OwnerProfile::factory()->for($user)->create(['workspace_id' => $this->branchA->id]);
        $profile->linkIdentity(app(IdentityVault::class)->findOrCreate($this->branchA->id, 'national_id', 'A012345'));

        return [$user, $profile];
    })();

    $this->actingAs($adminA)->get(workspaceUrl($this->branchA, "/owners/{$profileA->id}"))
        ->assertOk();

    $page = $this->actingAs($adminA)->get(workspaceUrl($this->branchA, "/owners/{$profileA->id}"));
    $content = $page->getContent();

    expect($content)->not->toContain($profileA->identityRegistry->getRawOriginal('id_hash'))
        ->and($content)->not->toContain('enc:v1:');
});

it('keeps preference pivots scoped through their profile references', function () {
    $userA = User::factory()->create();
    joinWorkspace($userA, $this->branchA, 'Client');
    $profileA = ClientProfile::factory()->for($userA)->create(['workspace_id' => $this->branchA->id]);

    $preference = ClientPreference::factory()->default()->create([
        'workspace_id' => $this->branchA->id,
        'client_profile_id' => $profileA->id,
    ]);

    expect($preference->clientProfile->is($profileA))->toBeTrue()
        ->and($preference->workspace_id)->toBe($this->branchA->id);
});
