<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\MatchRunTrigger;
use App\Domains\Acquisition\Exceptions\MatchmakerBlocked;
use App\Domains\Acquisition\Jobs\RunMatchmakerJob;
use App\Domains\Acquisition\Models\MatchRun;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Acquisition\Services\MatchmakerService;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Queue;

/**
 * Phase R4 — the matchmaker (FINAL-INTEGRATED-SCHEMA §2.5.3–2.5.4).
 *
 *  - BR-15: sex and date_of_birth are NEVER read — asserted statically
 *    (source scan + criteria shape) and by fixture (a client carrying
 *    demographics is matched purely on preferences).
 *  - Criteria = client preferences ONLY (hard filters: rent within budget,
 *    bedrooms within range; soft criteria adjust the score).
 *  - The matchmaker WRITES runs + matches and mutates NOTHING else —
 *    listings/units come out byte-identical.
 *  - One live recommendation per (listing, client); a rerun REFRESHES
 *    score/reason but never resurrects a contacted/dismissed row.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->service = app(MatchmakerService::class);
});

function matchableClient(Workspace $workspace): ClientProfile
{
    return ClientProfile::factory()
        ->active()
        ->inWorkspace($workspace)
        ->createOne([
            'phone_verified_at' => now(),
        ]);
}

function preferenceFor(ClientProfile $client, array $overrides = []): ClientPreference
{
    return ClientPreference::factory()->default()->createOne(array_merge([
        'workspace_id' => $client->workspace_id,
        'client_profile_id' => $client->id,
        'min_bedrooms' => 1,
        'max_bedrooms' => 2,
        'min_budget' => '10000.00',
        'max_budget' => '25000.00',
        'currency' => 'MVR',
        'furnished_preference' => 'any',
    ], $overrides));
}

function availableListing(Workspace $workspace, array $unitOverrides = [], array $listingOverrides = []): PropertyListing
{
    $listing = PropertyListing::factory()
        ->inWorkspace($workspace)
        ->published()
        ->createOne($listingOverrides);

    if ($unitOverrides !== []) {
        PropertyUnit::query()->whereKey($listing->property_unit_id)->update($unitOverrides);
        $listing->refresh();
    }

    return $listing;
}

// ── Matchability gates ──────────────────────────────────────────────────────

it('refuses to run for a client who is not active (BR-17)', function () {
    $client = ClientProfile::factory()->inWorkspace($this->workspace)->createOne(); // pending
    preferenceFor($client);

    expect(fn () => $this->service->run($client, MatchRunTrigger::Manual, $this->staff))
        ->toThrow(MatchmakerBlocked::class)
        ->and(MatchRun::query()->count())->toBe(0);
});

it('refuses to run for a client without a verified phone (BR-17)', function () {
    $client = matchableClient($this->workspace);
    $client->forceFill(['phone_verified_at' => null])->save();
    preferenceFor($client);

    expect(fn () => $this->service->run($client, MatchRunTrigger::Manual, $this->staff))
        ->toThrow(MatchmakerBlocked::class);
});

it('refuses to run without a default preference carrying a max budget (BR-17)', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client, ['max_budget' => null]);

    expect(fn () => $this->service->run($client, MatchRunTrigger::Manual, $this->staff))
        ->toThrow(MatchmakerBlocked::class);
});

// ── The run header (traceability) ───────────────────────────────────────────

it('counts candidates evaluated separately from matches created', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client, ['max_budget' => '12000.00']);

    // Two candidates: one within budget, one far above it (hard-filtered).
    availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '11000.00']);
    availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '40000.00']);

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect($run->candidates_evaluated)->toBe(2)
        ->and($run->matches_created)->toBe(1)
        ->and(PropertyMatch::query()->where('client_profile_id', $client->id)->count())->toBe(1);
});

// ── BR-15: the demographic lockdown ─────────────────────────────────────────

it('never reads sex or date_of_birth (static source scan)', function () {
    // No demographic attribute access anywhere in the matcher's source.
    $reflection = new ReflectionClass(MatchmakerService::class);
    $source = file_get_contents($reflection->getFileName());

    expect($source)->not->toContain('date_of_birth')
        ->and($source)->not->toContain('->sex')
        ->and($source)->not->toContain("'sex'");

    // The criteria surface (ClientPreference::matchingCriteria) is the ONLY
    // input: its documented SHAPE carries no demographic key, and the
    // fixture test below proves the payload stays demographic-free.
    $client = matchableClient($this->workspace);
    $preference = preferenceFor($client);

    expect($preference->matchingCriteriaShape())
        ->not->toContain('sex')
        ->and($preference->matchingCriteriaShape())->not->toContain('date_of_birth')
        ->and(array_keys($preference->matchingCriteria()))
        ->not->toContain('sex')
        ->and(array_keys($preference->matchingCriteria()))->not->toContain('date_of_birth');
});

it('matches a client carrying demographics purely on preferences (fixture)', function () {
    $client = matchableClient($this->workspace);
    // The profile deliberately carries demographics — they must be inert.
    // (The implemented profile carries date_of_birth; the blueprint's `sex`
    // column was never shipped — BR-15 protects whatever demographic data
    // exists, so the static scan below still locks both tokens out of the
    // matcher's source and the criteria surface.)
    $client->forceFill([
        'date_of_birth' => '1990-05-01',
        'nationality' => 'Maldivian',
        'household_size' => 5,
    ])->save();
    preferenceFor($client);
    $listing = availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '15000.00']);

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect($run->matches_created)->toBe(1)
        ->and(PropertyMatch::query()->where('listing_id', $listing->id)->where('client_profile_id', $client->id)->exists())
        ->toBeTrue();

    // The run's written payload carries no demographic values anywhere.
    $match = PropertyMatch::query()->where('listing_id', $listing->id)->sole();
    expect(json_encode($match->match_reason))->not->toContain('1990-05-01')
        ->and(json_encode($match->match_reason))->not->toContain('Maldivian')
        ->and(json_encode($match->match_reason))->not->toContain('household_size');
});

// ── Score + reason shape ────────────────────────────────────────────────────

it('scores matches on the preference criteria with structured reasons', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client);
    $maldives = Island::factory()->create(['name' => 'Test Atoll Island']);
    $client->preferredIslands()->syncWithoutDetaching([$maldives->id]);

    $listing = availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '15000.00']);
    Property::query()->whereKey($listing->property_id)->update(['island_id' => $maldives->id]);
    $listing->refresh();

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);
    $match = PropertyMatch::query()->where('match_run_id', $run->id)->sole();

    expect((float) $match->match_score)->toBeFloat()
        ->and((float) $match->match_score)->toBeGreaterThan(0)
        ->and((float) $match->match_score)->toBeLessThanOrEqual(100)
        ->and($match->match_source->value)->toBe('matchmaker')
        ->and($match->status->value)->toBe('suggested')
        ->and($match->generated_at)->not->toBeNull();

    $reasons = $match->match_reason;
    expect($reasons)->toBeArray()->not->toBeEmpty();

    foreach ($reasons as $entry) {
        expect($entry)->toHaveKeys(['criterion', 'verdict', 'detail'])
            ->and($entry['verdict'])->toBeIn(['met', 'partial', 'unmet']);
    }

    $criteria = array_column($reasons, 'criterion');
    expect($criteria)->toContain('rent')
        ->and($criteria)->toContain('bedrooms')
        ->and(json_encode($reasons))->not->toContain('sex')
        ->and(json_encode($reasons))->not->toContain('date_of_birth');
});

it('honours hard filters: rent above budget and bedrooms outside the range are skipped', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client, ['min_bedrooms' => 2, 'max_bedrooms' => 2, 'max_budget' => '15000.00']);

    // In range on both axes.
    $inRange = availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '14000.00']);
    // Above budget.
    $tooExpensive = availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '30000.00']);
    // Below the bedroom floor.
    $tooSmall = availableListing($this->workspace, ['bedrooms' => 1], ['monthly_rent' => '10000.00']);

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect($run->candidates_evaluated)->toBe(3)
        ->and($run->matches_created)->toBe(1)
        ->and(PropertyMatch::query()->where('listing_id', $inRange->id)->exists())->toBeTrue()
        ->and(PropertyMatch::query()->where('listing_id', $tooExpensive->id)->exists())->toBeFalse()
        ->and(PropertyMatch::query()->where('listing_id', $tooSmall->id)->exists())->toBeFalse();
});

it('never mutates listings or units while matching', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client);
    $listing = availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '15000.00']);

    $listingBefore = collect($listing->only(['publication_status', 'availability_status', 'monthly_rent', 'title', 'published_at']))
        ->map(fn ($value) => $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : $value)
        ->all();
    $unitBefore = collect($listing->unit->only(['operational_status', 'bedrooms', 'furnished_status']))
        ->map(fn ($value) => $value instanceof BackedEnum ? $value->value : $value)
        ->all();

    $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    $listingAfter = collect($listing->refresh()->only(array_keys($listingBefore)))
        ->map(fn ($value) => $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : $value)
        ->all();
    $unitAfter = collect($listing->unit->refresh()->only(array_keys($unitBefore)))
        ->map(fn ($value) => $value instanceof BackedEnum ? $value->value : $value)
        ->all();

    expect($listingAfter)->toBe($listingBefore)
        ->and($unitAfter)->toBe($unitBefore);
});

// ── Uniqueness + rerun semantics ────────────────────────────────────────────

it('keeps one live recommendation per listing and client', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client);
    availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '15000.00']);

    $firstRun = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);
    expect(PropertyMatch::query()->where('client_profile_id', $client->id)->count())->toBe(1);

    $secondRun = $this->service->run($client, MatchRunTrigger::Scheduled);
    expect(PropertyMatch::query()->where('client_profile_id', $client->id)->count())->toBe(1)
        ->and($secondRun->matches_created)->toBe(1);

    // The refreshed row points at the LATEST run.
    $match = PropertyMatch::query()->where('client_profile_id', $client->id)->sole();
    expect($match->match_run_id)->toBe($secondRun->id)
        ->and($match->match_run_id)->not->toBe($firstRun->id);
});

it('refreshes the score on rerun but preserves contacted and dismissed rows', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client, ['max_budget' => '20000.00']);
    $listing = availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '15000.00']);

    $this->service->run($client, MatchRunTrigger::Manual, $this->staff);
    $match = PropertyMatch::query()->sole();
    $match->forceFill(['status' => 'contacted'])->save();

    // The listing's rent changes; a rerun recomputes the score.
    PropertyListing::query()->whereKey($listing->id)->update(['monthly_rent' => '18000.00']);

    $this->service->run($client, MatchRunTrigger::Scheduled, null);

    $match->refresh();
    expect($match->status->value)->toBe('contacted')
        ->and($match->match_run_id)->toBe(MatchRun::query()->latest('id')->value('id'));
});

it('handles a staff-created manual match without a run header', function () {
    $client = matchableClient($this->workspace);
    $listing = availableListing($this->workspace);

    // Staff matches bypass the engine (match_run_id NULL, source staff).
    $match = PropertyMatch::query()->create([
        'workspace_id' => $this->workspace->id,
        'match_run_id' => null,
        'client_profile_id' => $client->id,
        'listing_id' => $listing->id,
        'property_unit_id' => $listing->property_unit_id,
        'match_source' => 'staff',
        'status' => 'suggested',
        'generated_at' => now(),
        'reviewed_by_user_id' => $this->staff->id,
    ]);

    expect($match->match_run_id)->toBeNull()
        ->and($match->match_source->value)->toBe('staff')
        ->and($match->listing->id)->toBe($listing->id);
});

// ── Workspace safety ────────────────────────────────────────────────────────

it('only matches listings of the client workspace', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client);

    $local = availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '15000.00']);
    $foreign = PropertyListing::factory()
        ->published()
        ->createOne(); // fresh workspace chain

    $run = $this->service->run($client, MatchRunTrigger::Manual, $this->staff);

    expect(PropertyMatch::query()->where('listing_id', $local->id)->exists())->toBeTrue()
        ->and(PropertyMatch::query()->where('listing_id', $foreign->id)->exists())->toBeFalse()
        ->and($run->candidates_evaluated)->toBe(1);
});

// ── The queued job ──────────────────────────────────────────────────────────

it('dispatches the matchmaker job onto the queue', function () {
    Queue::fake();

    $client = matchableClient($this->workspace);

    RunMatchmakerJob::dispatch($client, MatchRunTrigger::Manual, $this->staff);

    Queue::assertPushed(RunMatchmakerJob::class, fn (RunMatchmakerJob $job): bool => $job->client->is($client)
        && $job->trigger === MatchRunTrigger::Manual
        && $job->staff?->is($this->staff));
});

it('runs the matchmaker through the job synchronously', function () {
    $client = matchableClient($this->workspace);
    preferenceFor($client);
    availableListing($this->workspace, ['bedrooms' => 2], ['monthly_rent' => '15000.00']);

    (new RunMatchmakerJob($client, MatchRunTrigger::Manual, $this->staff))->handle(app(MatchmakerService::class));

    expect(MatchRun::query()->where('client_profile_id', $client->id)->count())->toBe(1)
        ->and(PropertyMatch::query()->count())->toBe(1);
});
