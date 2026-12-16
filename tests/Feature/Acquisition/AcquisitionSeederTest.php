<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Enums\MatchRunStatus;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\MatchRun;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\AcquisitionDemoSeeder;

use function Pest\Laravel\seed;

/**
 * Phase R4 — the AcquisitionDemoSeeder dataset contract (roadmap §R4/§5):
 *   - a portal inquiry from client-1 that CONVERTED (produced an application),
 *   - an anonymous walk-in inquiry still in the queue,
 *   - one match run for client-1 with exactly two live matches,
 *   - one application UNDER REVIEW on the Malé offer.
 *
 * The dataset rides on the full foundation stack; the seeder publishes one
 * extra offer on the Hulhumalé building's unit B-1 through the REAL
 * ListingLifecycle so the match run has two searchable candidates.
 */
beforeEach(function () {
    config(['workspaces.default_workspace_slug' => 'default']);

    $this->seed([
        RoleAndPermissionSeeder::class,
        WorkspaceSeeder::class,
        UserSeeder::class,
        ModuleSeeder::class,
        GeographySeeder::class,
        BranchSeeder::class,
        BranchServiceAreaSeeder::class,
        PropertyTypeSeeder::class,
        ProfileDemoSeeder::class,
        PropertyDemoSeeder::class,
        ListingDemoSeeder::class,
    ]);
});

function acquisitionDemoWorkspace(): Workspace
{
    return Workspace::query()->where('slug', (string) config('workspaces.default_workspace_slug', 'default'))->sole();
}

it('seeds the acquisition slice: inquiries, one match run with two matches, one application', function () {
    seed(AcquisitionDemoSeeder::class);

    $workspace = acquisitionDemoWorkspace();

    // Exactly two inquiries: the converted portal lead and the walk-in.
    $inquiries = ClientInquiry::query()->where('workspace_id', $workspace->id)->get();
    expect($inquiries)->toHaveCount(2);

    $converted = $inquiries->first(fn (ClientInquiry $i): bool => $i->status === InquiryStatus::Converted);
    $walkIn = $inquiries->first(fn (ClientInquiry $i): bool => $i->source->value === 'walk_in');

    expect($converted)->not->toBeNull()
        ->and($converted->source->value)->toBe('portal')
        ->and($converted->client_profile_id)->not->toBeNull()
        ->and($walkIn)->not->toBeNull()
        ->and($walkIn->contact_name)->not->toBeNull()
        ->and($walkIn->status)->toBe(InquiryStatus::New);

    // One match run with exactly two matches (references + scores set).
    $runs = MatchRun::query()->where('workspace_id', $workspace->id)->get();
    expect($runs)->toHaveCount(1);

    $run = $runs->sole();
    $matches = PropertyMatch::query()->where('match_run_id', $run->id)->get();
    expect($run->status)->toBe(MatchRunStatus::Completed)
        ->and($matches)->toHaveCount(2)
        ->and($run->matches_created)->toBe(2)
        ->and($matches->every(fn (PropertyMatch $m) => $m->match_score !== null))->toBeTrue()
        ->and($matches->every(fn (PropertyMatch $m) => $m->match_reason !== null))->toBeTrue()
        ->and($matches->pluck('listing_id')->unique())->toHaveCount(2);

    // One application under review on the Malé apartment's offer.
    $applications = RentalApplication::query()->where('workspace_id', $workspace->id)->get();
    expect($applications)->toHaveCount(1);

    $application = $applications->sole();
    $maleListing = PropertyListing::query()
        ->where('workspace_id', $workspace->id)
        ->where('listing_reference', 'like', 'LST-ML-%')
        ->sole();

    expect($application->status)->toBe(ApplicationStatus::UnderReview)
        ->and($application->listing_id)->toBe($maleListing->id)
        ->and($application->submitted_at)->not->toBeNull()
        ->and($application->reviewed_by_user_id)->not->toBeNull();
});

it('gives every acquisition row its reference from the workspace sequences', function () {
    seed(AcquisitionDemoSeeder::class);

    $workspace = acquisitionDemoWorkspace();

    expect(ClientInquiry::query()->where('workspace_id', $workspace->id)->pluck('inquiry_reference'))
        ->each->toMatch('/^INQ-[A-Z]{2}-\d{5}$/')
        ->and(RentalApplication::query()->where('workspace_id', $workspace->id)->pluck('application_reference'))
        ->each->toMatch('/^APP-[A-Z]{2}-\d{5}$/');

    expect(WorkspaceSequence::query()
        ->where('workspace_id', $workspace->id)
        ->whereIn('sequence_type', ['inquiry', 'application'])
        ->pluck('sequence_type'))->toContain('application');
});

it('is idempotent on re-seed', function () {
    seed(AcquisitionDemoSeeder::class);
    $workspace = acquisitionDemoWorkspace();

    $counts = [
        'inquiries' => ClientInquiry::query()->where('workspace_id', $workspace->id)->count(),
        'runs' => MatchRun::query()->where('workspace_id', $workspace->id)->count(),
        'matches' => PropertyMatch::query()->where('workspace_id', $workspace->id)->count(),
        'applications' => RentalApplication::query()->where('workspace_id', $workspace->id)->count(),
    ];

    seed(AcquisitionDemoSeeder::class);

    expect(ClientInquiry::query()->where('workspace_id', $workspace->id)->count())->toBe($counts['inquiries'])
        ->and(MatchRun::query()->where('workspace_id', $workspace->id)->count())->toBe($counts['runs'])
        ->and(PropertyMatch::query()->where('workspace_id', $workspace->id)->count())->toBe($counts['matches'])
        ->and(RentalApplication::query()->where('workspace_id', $workspace->id)->count())->toBe($counts['applications']);
});

it('guards its prerequisites and skips instead of throwing', function () {
    // A bare workspace without the property foundation — the seeder must
    // skip (warn), never break seeding.
    $workspace = Workspace::factory()->create(['slug' => 'prereq-check']);

    config(['workspaces.default_workspace_slug' => 'prereq-check']);
    seed(AcquisitionDemoSeeder::class);

    expect(ClientInquiry::query()->where('workspace_id', $workspace->id)->count())->toBe(0);
});
