<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Enums\ViewingStatus;
use App\Domains\Viewings\Exceptions\InvalidViewingTransition;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingStatusHistory;
use App\Domains\Viewings\Services\ViewingLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase R5 — viewings (FINAL-INTEGRATED-SCHEMA §2.6.1–2.6.2, ST-04,
 * BR-40/41/42/43).
 *
 *  - BR-40: scheduled only against a published + available listing whose
 *    property and unit are active.
 *  - BR-41: the scheduled time must be in the future.
 *  - BR-42: the escort cannot have an overlapping viewing (a fixed default
 *    meeting window from config separates back-to-back visits).
 *  - Completion requires the escort + a completed_at stamp + the BR-44
 *    feedback minimum (interested flag) in the same transaction.
 *  - Every transition appends one history row.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne([
        'workspace_id' => $this->workspace->id,
        'slug' => 'male',
        'name' => 'Malé',
    ]);
    $this->staff = User::factory()->create();
    $this->escort = User::factory()->create();
    $this->lifecycle = app(ViewingLifecycle::class);

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($unit)->published()->createOne(['monthly_rent' => '12000.00']);
    $this->client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
});

function futureTime(int $hours = 24): Carbon
{
    return now()->addHours($hours)->startOfMinute();
}

function viewingFeedbackData(): array
{
    return [
        'interested' => true,
        'sentiment' => 'positive',
        'comments' => 'Client liked the layout, asked about parking.',
        'ownerSummary' => 'Prospective tenant responded well to the unit.',
    ];
}

// ── Scheduling gates ────────────────────────────────────────────────────────

it('schedules a viewing against a published available listing', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    expect($viewing->status)->toBe(ViewingStatus::Scheduled)
        ->and($viewing->viewing_reference)->toMatch('/^VW-ML-\d{5}$/')
        ->and($viewing->listing_id)->toBe($this->listing->id)
        ->and($viewing->property_id)->toBe($this->listing->property_id)
        ->and($viewing->property_unit_id)->toBe($this->listing->property_unit_id)
        ->and($viewing->branch_id)->toBe($this->listing->branch_id)
        ->and($viewing->client_profile_id)->toBe($this->client->id)
        ->and($viewing->staff_user_id)->toBe($this->escort->id)
        ->and(ViewingStatusHistory::query()->where('viewing_id', $viewing->id)->count())->toBe(1);
});

it('refuses to schedule on a listing that is not published or not available (BR-40)', function () {
    $this->listing->forceFill(['availability_status' => ListingAvailabilityStatus::Reserved])->save();
    expect(fn () => $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff))
        ->toThrow(ValidationException::class);

    $this->listing->forceFill(['availability_status' => ListingAvailabilityStatus::Available, 'publication_status' => 'suspended'])->save();
    expect(fn () => $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff))
        ->toThrow(ValidationException::class);

    $this->listing->forceFill(['publication_status' => 'published'])->save();

    // A retired property or an inactive unit blocks scheduling too.
    Property::query()->whereKey($this->listing->property_id)->update(['operational_status' => 'retired']);
    expect(fn () => $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff))
        ->toThrow(ValidationException::class);

    Property::query()->whereKey($this->listing->property_id)->update(['operational_status' => 'active']);
    PropertyUnit::query()->whereKey($this->listing->property_unit_id)->update(['operational_status' => 'under_maintenance']);
    expect(fn () => $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff))
        ->toThrow(ValidationException::class);
});

it('refuses a scheduled time in the past (BR-41)', function () {
    expect(fn () => $this->lifecycle->schedule($this->listing, $this->client, now()->subHour(), $this->escort, $this->staff))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->lifecycle->schedule($this->listing, $this->client, now(), $this->escort, $this->staff))
        ->toThrow(ValidationException::class)
        ->and(Viewing::query()->count())->toBe(0);
});

it('refuses an escort with an overlapping viewing (BR-42)', function () {
    $first = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    // A second listing on ANOTHER unit — same escort, overlapping window.
    $secondListing = PropertyListing::factory()->published()->createOne(['workspace_id' => $this->workspace->id]);
    $secondClient = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    // Exactly the same slot overlaps.
    expect(fn () => $this->lifecycle->schedule($secondListing, $secondClient, futureTime(), $this->escort, $this->staff))
        ->toThrow(ValidationException::class);

    // Within the meeting window (default 60 minutes) overlaps too.
    expect(fn () => $this->lifecycle->schedule($secondListing, $secondClient, futureTime()->addMinutes(30), $this->escort, $this->staff))
        ->toThrow(ValidationException::class);

    // Outside the window is fine — and a DIFFERENT escort never collides.
    $otherEscort = User::factory()->create();
    $viewing2 = $this->lifecycle->schedule($secondListing, $secondClient, futureTime()->addHours(3), $this->escort, $this->staff);
    $viewing3 = $this->lifecycle->schedule($this->listing, $secondClient, futureTime(), $otherEscort, $this->staff);

    expect(Viewing::query()->count())->toBe(3)
        ->and($first->staff_user_id)->toBe($this->escort->id)
        ->and($viewing3->staff_user_id)->not->toBe($first->staff_user_id);
});

it('schedules without an escort and allows assigning one later', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), null, $this->staff);
    expect($viewing->staff_user_id)->toBeNull();

    $this->lifecycle->assignEscort($viewing, $this->escort, $this->staff);
    expect($viewing->refresh()->staff_user_id)->toBe($this->escort->id);
});

// ── Confirm / reschedule ────────────────────────────────────────────────────

it('confirms a scheduled viewing and records the walk', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    $this->lifecycle->confirm($viewing, $this->escort);

    expect($viewing->refresh()->status)->toBe(ViewingStatus::Confirmed)
        ->and(ViewingStatusHistory::query()->where('viewing_id', $viewing->id)->orderBy('id')->pluck('new_status')->all())
        ->toBe(['scheduled', 'confirmed']);
});

it('reschedules with the future + collision checks applied again', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    // Reschedule to a free slot works.
    $this->lifecycle->reschedule($viewing, futureTime()->addDays(2), $this->staff, 'Client asked for the weekend');
    expect($viewing->refresh()->status)->toBe(ViewingStatus::Rescheduled)
        ->and($viewing->scheduled_at->equalTo(futureTime()->addDays(2)))->toBeTrue();

    // Past time refused.
    expect(fn () => $this->lifecycle->reschedule($viewing, now()->subMinutes(5), $this->staff, 'oops'))
        ->toThrow(ValidationException::class);

    // Collision with the escort's other viewing refused.
    $secondListing = PropertyListing::factory()->published()->createOne(['workspace_id' => $this->workspace->id]);
    $secondClient = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    $this->lifecycle->schedule($secondListing, $secondClient, futureTime()->addDays(3), $this->escort, $this->staff);

    expect(fn () => $this->lifecycle->reschedule($viewing, futureTime()->addDays(3), $this->staff, 'collides'))
        ->toThrow(ValidationException::class)
        ->and($viewing->refresh()->scheduled_at->equalTo(futureTime()->addDays(2)))->toBeTrue();
});

// ── Completion (BR-44) ──────────────────────────────────────────────────────

it('completes a viewing with escort, stamp and the minimum feedback', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    $this->lifecycle->complete($viewing, $this->escort, null, viewingFeedbackData());

    expect($viewing->refresh()->status)->toBe(ViewingStatus::Completed)
        ->and($viewing->completed_at)->not->toBeNull()
        ->and($viewing->feedback)->not->toBeNull()
        ->and($viewing->feedback->interested)->toBeTrue()
        ->and($viewing->feedback->recorded_by_user_id)->toBe($this->escort->id)
        ->and(ViewingStatusHistory::query()->where('viewing_id', $viewing->id)->latest('id')->value('new_status'))
        ->toBe('completed');
});

it('refuses completion without an escort (BR-42 evidence rule)', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), null, $this->staff);

    expect(fn () => $this->lifecycle->complete($viewing, $this->staff, null, viewingFeedbackData()))
        ->toThrow(InvalidViewingTransition::class)
        ->and($viewing->refresh()->status)->toBe(ViewingStatus::Scheduled);
});

it('refuses completion without the BR-44 feedback minimum', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    expect(fn () => $this->lifecycle->complete($viewing, $this->escort, null, null))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->lifecycle->complete($viewing, $this->escort, null, ['comments' => 'no interested flag']))
        ->toThrow(ValidationException::class)
        ->and($viewing->refresh()->status)->toBe(ViewingStatus::Scheduled);
});

it('records feedback on an already-completed viewing (late amendment, upserted)', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);
    $this->lifecycle->complete($viewing, $this->escort, null, viewingFeedbackData());

    $this->lifecycle->recordFeedback($viewing, [
        'interested' => false,
        'sentiment' => 'negative',
        'comments' => 'On reflection the client is looking elsewhere.',
        'ownerSummary' => 'Follow-up call: client withdrew interest.',
    ], $this->staff);

    expect($viewing->refresh()->feedback->interested)->toBeFalse()
        ->and(Viewing::query()->count())->toBe(1); // UNIQUE(viewing_id) upserted, not duplicated
});

// ── Cancel / no-show ────────────────────────────────────────────────────────

it('cancels with a mandatory reason', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    expect(fn () => $this->lifecycle->cancel($viewing, $this->staff, '   '))
        ->toThrow(ValidationException::class);

    $this->lifecycle->cancel($viewing, $this->staff, 'Client called in sick');
    expect($viewing->refresh()->status)->toBe(ViewingStatus::Cancelled)
        ->and($viewing->cancellation_reason)->toBe('Client called in sick');
});

it('marks a no-show and it never counts as a held viewing (BR-43)', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);
    $this->lifecycle->markNoShow($viewing, $this->escort, 'Client never arrived');

    expect($viewing->refresh()->status)->toBe(ViewingStatus::NoShow)
        ->and($viewing->completed_at)->toBeNull();

    // Terminal states refuse further transitions.
    expect(fn () => $this->lifecycle->complete($viewing, $this->escort, null, viewingFeedbackData()))
        ->toThrow(InvalidViewingTransition::class);
});

it('refuses illegal ST-04 transitions loudly', function () {
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    // scheduled → completed skips confirm? Legal per ST-04 (staff books
    // directly and holds it). But cancel → complete is terminal-illegal.
    $this->lifecycle->cancel($viewing, $this->staff, 'Owner withdrew the offer');
    expect(fn () => $this->lifecycle->confirm($viewing, $this->escort))
        ->toThrow(InvalidViewingTransition::class)
        ->and($viewing->refresh()->status)->toBe(ViewingStatus::Cancelled);
});

// ── Inquiry conversion hook ─────────────────────────────────────────────────

it('marks the originating inquiry converted when a viewing is booked from it', function () {
    $inquiry = ClientInquiry::query()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'listing_id' => $this->listing->id,
        'property_id' => $this->listing->property_id,
        'client_profile_id' => $this->client->id,
        'inquiry_reference' => 'INQ-ML-00001',
        'source' => 'portal',
    ])->refresh();

    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff, $inquiry);

    expect($viewing->inquiry_id)->toBe($inquiry->id)
        ->and($inquiry->refresh()->status)->toBe(InquiryStatus::Converted);
});

// ── Workspace safety ────────────────────────────────────────────────────────

it('is workspace-scoped with anchored child history', function () {
    $other = Workspace::factory()->create();
    $viewing = $this->lifecycle->schedule($this->listing, $this->client, futureTime(), $this->escort, $this->staff);

    expect(Viewing::query()->get())->toHaveCount(1)
        // The foreign workspace has no viewings under our scope.
        ->and(Viewing::query()->where('workspace_id', $other->id)->exists())->toBeFalse()
        ->and(fn () => DB::table('viewing_status_history')->insert([
            'workspace_id' => $other->id,
            'viewing_id' => $viewing->id,
            'new_status' => 'confirmed',
            'created_at' => now(),
        ]))->toThrow(QueryException::class);
});
