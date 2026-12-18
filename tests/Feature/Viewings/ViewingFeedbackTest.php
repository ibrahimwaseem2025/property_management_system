<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedback;
use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use App\Domains\Viewings\Services\ViewingLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ViewingFeedbackCategorySeeder;

use function Pest\Laravel\seed;

/**
 * Phase R5 — viewing feedback + the owner-facing insight payload
 * (FINAL-INTEGRATED-SCHEMA §2.6.3–2.6.5, BR-43/44/45/46).
 *
 * The payload-key discipline: the owner response contains ONLY the
 * anonymised aggregate keys (owner_summary texts, counts, percentages) and
 * NEVER the staff comments or any client identity.
 */
beforeEach(function () {
    seed(ViewingFeedbackCategorySeeder::class);

    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->escort = User::factory()->create();
    $this->staff = User::factory()->create();
    $this->lifecycle = app(ViewingLifecycle::class);

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($unit)->published()->createOne();
    $this->ownerProfile = $this->listing->ownerProfile;

    config(['viewings.duration_minutes' => 60]);
});

function feedbackCompletedViewing(ViewingLifecycle $lifecycle, PropertyListing $listing, ?ClientProfile $client = null, ?array $feedback = null, ?string $reasonCode = null): Viewing
{
    $client ??= ClientProfile::factory()->active()->inWorkspace($listing->workspace_id)->createOne(['phone_verified_at' => now()]);
    $viewing = $lifecycle->schedule($listing, $client, now()->addHours(12)->startOfMinute(), User::factory()->create(), User::factory()->create());

    $payload = $feedback ?? [
        'interested' => true,
        'sentiment' => 'positive',
        'comments' => 'Staff-only verbatim note '.fake()->uuid(),
        'ownerSummary' => 'Anonymised owner note '.fake()->uuid(),
    ];

    $lifecycle->complete($viewing, $viewing->staff->refresh(), null, $payload);

    if ($reasonCode !== null) {
        $category = ViewingFeedbackCategory::query()->where('code', $reasonCode)->sole();
        $viewing->feedback->categories()->syncWithoutDetaching([$category->id]);
    }

    return $viewing;
}

// ── The feedback record ─────────────────────────────────────────────────────

it('stores one structured feedback record per completed viewing', function () {
    $viewing = feedbackCompletedViewing($this->lifecycle, $this->listing);

    expect($viewing->feedback)->toBeInstanceOf(ViewingFeedback::class)
        ->and($viewing->feedback->interested)->toBeTrue()
        ->and($viewing->feedback->sentiment->value)->toBe('positive')
        ->and($viewing->feedback->recorded_by_user_id)->not->toBeNull()
        // UNIQUE(viewing_id): one row only.
        ->and(ViewingFeedback::query()->count())->toBe(1);
});

it('seeds the standard reason vocabulary and keeps it idempotent', function () {
    seed(ViewingFeedbackCategorySeeder::class);

    expect(ViewingFeedbackCategory::query()->count())->toBe(ViewingFeedbackCategory::query()->count())
        ->and(ViewingFeedbackCategory::query()->pluck('code')->all())
        ->toContain('PRICE_HIGH')
        ->toContain('LOCATION_FAR')
        ->toContain('SIZE_TOO_SMALL');

    // Re-seed never duplicates.
    seed(ViewingFeedbackCategorySeeder::class);
    expect(ViewingFeedbackCategory::query()->where('code', 'PRICE_HIGH')->count())->toBe(1);
});

it('attaches several standard reasons to one feedback record', function () {
    $viewing = feedbackCompletedViewing($this->lifecycle, $this->listing);
    $priceHigh = ViewingFeedbackCategory::query()->where('code', 'PRICE_HIGH')->sole();
    $locationFar = ViewingFeedbackCategory::query()->where('code', 'LOCATION_FAR')->sole();

    $viewing->feedback->categories()->sync([$priceHigh->id, $locationFar->id]);

    expect($viewing->feedback->categories()->pluck('code')->all())
        ->toBe(['PRICE_HIGH', 'LOCATION_FAR']);
});
