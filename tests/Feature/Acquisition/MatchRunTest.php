<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\MatchRunStatus;
use App\Domains\Acquisition\Enums\MatchRunTrigger;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\MatchRun;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\MatchmakerService;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R4 — match runs (FINAL-INTEGRATED-SCHEMA §2.5.3): the traceability
 * header of every matching execution. One row per run carrying the trigger,
 * the criteria reference (the client's preference row, SET NULL on delete),
 * the evaluated/created counts and the running → completed|failed outcome.
 * Run rows are RESTRICT-protected while matches reference them.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->service = app(MatchmakerService::class);
});

function matchRunClient(Workspace $workspace): ClientProfile
{
    return ClientProfile::factory()
        ->active()
        ->inWorkspace($workspace)
        ->createOne(['phone_verified_at' => now()]);
}

function matchRunPreference(ClientProfile $client): ClientPreference
{
    return ClientPreference::factory()->default()->createOne([
        'workspace_id' => $client->workspace_id,
        'client_profile_id' => $client->id,
        'min_bedrooms' => 1,
        'max_bedrooms' => 2,
        'min_budget' => '10000.00',
        'max_budget' => '25000.00',
        'currency' => 'MVR',
    ]);
}

function matchRunListing(Workspace $workspace): PropertyListing
{
    $listing = PropertyListing::factory()
        ->inWorkspace($workspace)
        ->published()
        ->createOne(['monthly_rent' => '15000.00']);

    // A deterministic candidate: inside the preference band (1–2 BR).
    PropertyUnit::query()->whereKey($listing->property_unit_id)->update(['bedrooms' => 2]);

    return $listing->refresh();
}

it('keeps the run header traceable: trigger, criteria reference, actor, timestamps', function () {
    $client = matchRunClient($this->workspace);
    $preference = matchRunPreference($client);
    matchRunListing($this->workspace);

    $run = $this->service->run($client, MatchRunTrigger::ListingPublished, $this->staff);

    expect($run->trigger)->toBe(MatchRunTrigger::ListingPublished)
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

    expect(fn () => $run->delete())->toThrow(QueryException::class)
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
    ]))->toThrow(QueryException::class);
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
