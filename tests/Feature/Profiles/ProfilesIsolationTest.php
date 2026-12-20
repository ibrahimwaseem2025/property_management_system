expect($ownerProfileA->fresh()->phone)->not->toBe('hacked');
});

it('makes cross-workspace identity references physically impossible', function () {
    $registryA = $this->vault->findOrCreate($this->branchA->id, 'national_id', 'A012345');

    // An owner profile of workspace B cannot reference the registry row of A.
    $userB = User::factory()->create();
    expect(CatalogInspection::probeViolation(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $this->branchB->id, 'user_id' => $userB->id,
        'identity_registry_id' => $registryA->id, 'status' => 'pending',
        'payout_method' => 'bank_transfer', 'created_at' => now(), 'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect(CatalogInspection::probeViolation(fn () => DB::table('client_preferences')->insert([
        'workspace_id' => $this->branchA->id, 'client_profile_id' => $profileB->id,
        'is_default' => false, 'currency' => 'MVR', 'created_at' => now(), 'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect($here->isNot($there))->toBeTrue()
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

    expect(CatalogInspection::probeViolation(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $this->branchA->id, 'user_id' => $ownerA->id,
        'branch_id' => $foreignBranch->id, 'status' => 'pending',
        'payout_method' => 'bank_transfer', 'created_at' => now(), 'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);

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
