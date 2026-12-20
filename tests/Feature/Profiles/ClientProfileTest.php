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

    expect(CatalogInspection::probeViolation(fn () => DB::table('client_profiles')->insert([
        'workspace_id' => $this->workspace->id,
        'user_id' => $client->id,
        'status' => 'pending',
        'furnished' => 'any',
        'currency' => 'MVR',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);expect(CatalogInspection::probeViolation(fn () => $client->delete()))->toBeInstanceOf(QueryException::class);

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
