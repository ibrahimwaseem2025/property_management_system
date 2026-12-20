expect(CatalogInspection::probeViolation($run->trigger)->toBe(MatchRunTrigger::ListingPublished)
        ->and($run->client_profile_id)->toBe($client->id)
        ->and($run->client_preference_id)->toBe($preference->id)
        ->and($run->generated_by_user_id)->toBe($this->staff->id)
        ->and($run->generated_at)->not->toBeNull()
        ->and($run->status)->toBe(MatchRunStatus::Completed)
        ->and($run->candidates_evaluated)->toBe(1)
        ->and($run->matches_created)->toBe(1);
});

it('starts every run in the running state and completes it once written', function () {
    $client = matchRunClient($this->workspace);
    matchRunPreference($client);
    matchRunListing($this->workspace);

    // The service creates the header before evaluating; capture it via a
    // model event to observe the intermediate state.
    $observedStatus = null;
    MatchRun::creating(function (MatchRun $run) use (&$observedStatus): void {
        $observedStatus = $observedStatus ?? $run->status;
    });

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect($observedStatus)->toBe(MatchRunStatus::Running)
        ->and($run->refresh()->status)->toBe(MatchRunStatus::Completed);
});

it('records the failed state when evaluation throws, then rethrows', function () {
    $client = matchRunClient($this->workspace);
    matchRunPreference($client);

    $service = Mockery::mock(MatchmakerService::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('evaluateCandidates')->andThrow(new RuntimeException('boom'));
    app()->bind(MatchmakerService::class, fn () => $service);

    expect(fn () => app(MatchmakerService::class)->run($client, MatchRunTrigger::Manual, $this->staff))
        ->toThrow(RuntimeException::class);

    $run = MatchRun::query()->latest('id')->first();
    expect($run->status)->toBe(MatchRunStatus::Failed)
        ->and($run->client_profile_id)->toBe($client->id);
});

it("exposes the run's matches as a traceable collection", function () {
    $client = matchRunClient($this->workspace);
    $preference = matchRunPreference($client);
    matchRunListing($this->workspace);

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect($run->matches)->toHaveCount(1)
        ->and($run->matches->first()->match_run_id)->toBe($run->id)
        ->and($run->clientProfile->is($client))->toBeTrue()
        ->and($run->clientPreference->id)->toBe($preference->id);
});

it('protects run rows from deletion while matches reference them (RESTRICT)', function () {
    $client = matchRunClient($this->workspace);
    matchRunPreference($client);
    matchRunListing($this->workspace);

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect(CatalogInspection::probeViolation(fn () => $run->delete()))->toBeInstanceOf(QueryException::class)
        ->and(MatchRun::query()->find($run->id))->not->toBeNull();
});

it('deletes the run header with its workspace when nothing restricts it (cascade anchor)', function () {
    // A run with zero matches (no listings to evaluate) has no RESTRICT
    // referencing it — the workspace cascade takes the header along (kit
    // convention; match rows would RESTRICT it, proven above).
    $client = matchRunClient($this->workspace);
    matchRunPreference($client);
    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect($run->matches)->toHaveCount(0);

    $this->workspace->delete();

    expect(MatchRun::query()->withoutGlobalScope('workspace')->whereKey($run->id)->exists())->toBeFalse();
});

it('indexes runs for the client history scan', function () {
    $client = matchRunClient($this->workspace);
    matchRunPreference($client);
    matchRunListing($this->workspace);
    $this->service->run($client, MatchRunTrigger::Manual, $this->staff);
    $this->service->run($client, MatchRunTrigger::Scheduled, null);

    $runs = MatchRun::query()->where('client_profile_id', $client->id)->orderBy('generated_at')->get();
    expect($runs)->toHaveCount(2)
        ->and($runs->first()->trigger)->toBe(MatchRunTrigger::Manual)
        ->and($runs->last()->trigger)->toBe(MatchRunTrigger::Scheduled);
});

it('is workspace-scoped like every business row', function () {
    $client = matchRunClient($this->workspace);
    matchRunPreference($client);
    matchRunListing($this->workspace);
    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    $other = Workspace::factory()->create();
    expect(MatchRun::query()->get())->toHaveCount(1)
        // The foreign workspace has no runs of its own.
        ->and(MatchRun::query()->where('workspace_id', $other->id)->exists())->toBeFalse();

    // A foreign (workspace, run) child pair is impossible (composite FK).
    $listing = matchRunListing($this->workspace);
    expect(fn () => DB::table('property_matches')->insert([
        'workspace_id' => $other->id,
        'match_run_id' => $run->id,
        'client_profile_id' => $client->id,
        'listing_id' => $listing->id,
        'property_unit_id' => $listing->property_unit_id,
        'match_source' => 'matchmaker',
        'status' => 'suggested',
        'generated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);
});

it('links an inquiry conversion trail without coupling the run to inquiries', function () {
    // The matchmaker is a read-only engine over preferences + listings: it
    // must not touch inquiries or applications (structural no-op check).
    $client = matchRunClient($this->workspace);
    matchRunPreference($client);
    matchRunListing($this->workspace);

    $inquiry = ClientInquiry::query()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => matchRunListing($this->workspace)->branch_id,
        'client_profile_id' => $client->id,
        'inquiry_reference' => 'INQ-ML-00999',
        'source' => 'portal',
    ])->refresh();
    $applicationCountBefore = RentalApplication::query()->count();

    $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    // The engine never touches the queue rows.
    expect($inquiry->refresh()->status->value)->toBe('new')
        ->and(RentalApplication::query()->count())->toBe($applicationCountBefore)
        ->and(PropertyListing::query()->withoutGlobalScope('workspace')->whereKey(matchRunListing($this->workspace)->id)->first()->publication_status->value)
        ->toBe('published');
});
