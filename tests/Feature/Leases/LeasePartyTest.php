expect(CatalogInspection::probeViolation($party->party_role)->toBe(LeasePartyRole::Guarantor)
        ->and($party->client_profile_id)->toBe($guarantorClient->id)
        ->and($party->owner_profile_id)->toBeNull()
        ->and($this->lease->parties()->count())->toBe(1);
});

it('records a co-owner party on the owner side', function () {
    $coOwner = OwnerProfile::factory()->active()->inWorkspace($this->workspace)->createOne();

    $party = LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'owner_profile_id' => $coOwner->id,
        'party_role' => 'co_owner',
    ]);

    expect($party->owner_profile_id)->toBe($coOwner->id)
        ->and($party->client_profile_id)->toBeNull();
});

it('refuses a party with BOTH profiles set (model + CHECK)', function () {
    expect(fn () => LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'client_profile_id' => $this->client->id,
        'party_role' => 'co_tenant',
    ]))->toThrow(ValidationException::class);

    // The CHECK constraint holds at the engine level too (raw insert,
    // identical SQL on SQLite and PostgreSQL).
    expect(CatalogInspection::probeViolation(fn () => DB::table('lease_parties')->insert([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'client_profile_id' => $this->client->id,
        'party_role' => 'co_tenant',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect(fn () => LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'party_role' => 'co_tenant',
    ]))->toThrow(ValidationException::class);

    expect(CatalogInspection::probeViolation(fn () => DB::table('lease_parties')->insert([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'party_role' => 'co_tenant',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect(CatalogInspection::probeViolation(fn () => DB::table('lease_parties')->insert([
        'workspace_id' => $other->id,
        'lease_id' => $this->lease->id,
        'client_profile_id' => $coTenant->id,
        'party_role' => 'co_tenant',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);

    // A lease row is RESTRICTed while parties reference it.
    $party = LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'client_profile_id' => $coTenant->id,
        'party_role' => 'co_tenant',
    ]);

    expect(fn () => $this->lease->delete()))->toBeInstanceOf(QueryException::class)
        ->and(LeaseParty::query()->find($party->id))->not->toBeNull();
});
