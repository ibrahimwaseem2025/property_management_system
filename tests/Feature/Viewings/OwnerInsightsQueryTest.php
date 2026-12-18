<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use App\Domains\Viewings\Services\OwnerInsightsQuery;
use App\Domains\Viewings\Services\ViewingLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\ViewingFeedbackCategorySeeder;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\seed;

/**
 * Phase R5 — the owner insights query (FINAL-INTEGRATED-SCHEMA §2.6.1
 * invariants + BR-43/45/46): total completed viewings, reason percentages
 * via the standard categories, and an anonymised timeline — a payload of
 * AGGREGATES only. The owner response contains owner_summary texts and
 * counts; never the staff `comments`, never a client identity.
 */
beforeEach(function () {
    seed(ViewingFeedbackCategorySeeder::class);

    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->lifecycle = app(ViewingLifecycle::class);

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($unit)->published()->createOne();
    $this->ownerProfile = $this->listing->ownerProfile;
});

function insightsViewing(ViewingLifecycle $lifecycle, PropertyListing $listing, ?string $reasonCode = null, bool $interested = true): Viewing
{
    $client = ClientProfile::factory()->active()->inWorkspace($listing->workspace_id)->createOne(['phone_verified_at' => now()]);
    $viewing = $lifecycle->schedule($listing, $client, now()->addHours(12)->startOfMinute(), User::factory()->create(), User::factory()->create());

    $lifecycle->complete($viewing, $viewing->staff->refresh(), null, [
        'interested' => $interested,
        'sentiment' => $interested ? 'positive' : 'negative',
        'comments' => 'Verbatim staff note '.fake()->uuid(),
        'ownerSummary' => 'Anonymised owner note '.fake()->uuid(),
    ]);

    if ($reasonCode !== null) {
        $category = ViewingFeedbackCategory::query()->where('code', $reasonCode)->sole();
        $viewing->feedback->categories()->syncWithoutDetaching([$category->id]);
    }

    return $viewing;
}

it('computes reason percentages against a fixed fixture', function () {
    // Four completed viewings with feedback: PRICE_HIGH ×2, LOCATION_FAR ×1,
    // CONDITION_POOR ×1 (interested only, no category).
    insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH');
    insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH');
    insightsViewing($this->lifecycle, $this->listing, 'LOCATION_FAR');
    insightsViewing($this->lifecycle, $this->listing);

    $payload = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);

    expect($payload['total_viewings_completed'])->toBe(4)
        ->and($payload['reason_responses'])->toBe(4)
        ->and($payload['percentages_disclosed'])->toBeTrue()
        ->and($payload['reason_percentages']['PRICE_HIGH'])->toBe(50.0)
        ->and($payload['reason_percentages']['LOCATION_FAR'])->toBe(25.0)
        // CONDITION_POOR never appeared as a reason — absent from the map.
        ->and($payload['reason_percentages'])->not->toHaveKey('CONDITION_POOR');
});

it('counts only completed viewings (BR-43) in the totals', function () {
    insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH');

    $client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    $cancelled = $this->lifecycle->schedule($this->listing, $client, now()->addHours(9)->startOfMinute(), User::factory()->create(), User::factory()->create());
    $this->lifecycle->cancel($cancelled, $cancelled->staff->refresh(), 'Client cancelled');

    $noShow = $this->lifecycle->schedule($this->listing, $client, now()->addHours(10)->startOfMinute(), User::factory()->create(), User::factory()->create());
    $this->lifecycle->markNoShow($noShow, $noShow->staff->refresh(), 'Never arrived');

    $payload = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);

    expect($payload['total_viewings_completed'])->toBe(1)
        ->and($payload['reason_responses'])->toBe(1)
        ->and($payload['timeline'])->toHaveCount(1);
});

it('withholds percentages below the minimum-n threshold (UD-17, default 3)', function () {
    insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH');
    insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH');

    $payload = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);

    expect($payload['min_responses'])->toBe(3)
        ->and($payload['percentages_disclosed'])->toBeFalse()
        ->and($payload['reason_percentages'])->toBe([]);

    // The threshold is a setting — raising it to 2 discloses the chart.
    $settings = AppSetting::current();
    $settings->forceFill(['viewing_feedback_min_responses' => 2])->save();
    Cache::flush();

    $payload = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);
    expect($payload['percentages_disclosed'])->toBeTrue()
        ->and($payload['reason_percentages']['PRICE_HIGH'])->toBe(100.0);
});

it('returns the exact anonymised payload keys and never leaks identity', function () {
    insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH');

    $payload = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);

    expect(array_keys($payload))->toBe([
        'total_viewings_completed',
        'reason_responses',
        'min_responses',
        'percentages_disclosed',
        'reason_percentages',
        'timeline',
    ]);

    foreach ($payload['timeline'] as $entry) {
        expect(array_keys($entry))->toBe(['date', 'interested', 'owner_summary'])
            ->and($entry)->not->toHaveKey('client_profile_id')
            ->and($entry)->not->toHaveKey('client_name');
    }

    // The staff-only verbatim comments never travel to the owner.
    expect(json_encode($payload))->not->toContain('Verbatim staff note')
        ->and(json_encode($payload))->not->toContain('comments');
});

it('builds the anonymised timeline chronologically with the owner summaries', function () {
    $first = insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH', interested: false);
    $second = insightsViewing($this->lifecycle, $this->listing, 'SIZE_TOO_SMALL', interested: true);

    $payload = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);

    expect($payload['timeline'])->toHaveCount(2)
        ->and($payload['timeline'][0]['date'])->toBe($first->completed_at->toDateString())
        ->and($payload['timeline'][0]['interested'])->toBeFalse()
        ->and($payload['timeline'][1]['date'])->toBe($second->completed_at->toDateString())
        ->and($payload['timeline'][1]['owner_summary'])->not->toBeNull();
});

it('scopes the insights to the owner profile identity', function () {
    // One response per owner — disclose by dropping the threshold to 1.
    $settings = AppSetting::current();
    $settings->forceFill(['viewing_feedback_min_responses' => 1])->save();
    Cache::flush();

    insightsViewing($this->lifecycle, $this->listing, 'PRICE_HIGH');

    $otherListing = PropertyListing::factory()->published()->createOne(['workspace_id' => $this->workspace->id]);
    insightsViewing($this->lifecycle, $otherListing, 'LOCATION_FAR');

    $mine = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);
    $theirs = app(OwnerInsightsQuery::class)->forOwner($otherListing->ownerProfile);

    expect($mine['total_viewings_completed'])->toBe(1)
        ->and($theirs['total_viewings_completed'])->toBe(1)
        ->and($mine['reason_percentages']['PRICE_HIGH'] ?? null)->toBe(100.0)
        ->and($theirs['reason_percentages']['LOCATION_FAR'] ?? null)->toBe(100.0);
});

it('returns the empty payload shape for an owner without viewings', function () {
    $payload = app(OwnerInsightsQuery::class)->forOwner($this->ownerProfile);

    expect($payload)->toBe([
        'total_viewings_completed' => 0,
        'reason_responses' => 0,
        'min_responses' => 3,
        'percentages_disclosed' => false,
        'reason_percentages' => [],
        'timeline' => [],
    ]);
});
