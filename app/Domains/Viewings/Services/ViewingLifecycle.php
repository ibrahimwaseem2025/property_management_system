<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Services;

use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Services\InquiryLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Enums\ClientProfileStatus;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Enums\PropertyOperationalStatus;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Enums\UnitOperationalStatus;
use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Services\AllocatedReference;
use App\Domains\Property\Services\ReferenceAllocator;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Enums\ViewingStatus;
use App\Domains\Viewings\Exceptions\InvalidViewingTransition;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedback;
use App\Domains\Viewings\Models\ViewingStatusHistory;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ViewingLifecycle — the ST-04 state machine for viewings (Phase R5,
 * FINAL-INTEGRATED-SCHEMA §2.6.1–2.6.3). Every transition validates
 * against the approved transition map, writes one append-only history row
 * and happens through this service — controllers never mutate status.
 *
 * THE SCHEDULING GATE (BR-40): published + available offer, active
 * property + unit, active client — the same discipline as the listing
 * publish gate.
 *
 * BR-41: the scheduled time must be in the FUTURE — at scheduling AND at
 * every reschedule.
 *
 * BR-42: the escort must not have an overlapping viewing. With no duration
 * column in the approved schema, overlap is defined by the fixed meeting
 * window (config `viewings.duration_minutes`, default 60) — two viewings
 * whose windows intersect collide; a DIFFERENT escort never collides.
 *
 * COMPLETION: requires the escort stamped (staff_user_id), stamps
 * completed_at, and enforces BR-44 in the SAME transaction — the
 * interested flag at minimum (written as the viewing_feedback row, or
 * already present for a late amendment).
 */
class ViewingLifecycle
{
    public function __construct(
        private readonly ReferenceAllocator $allocator,
        private readonly InquiryLifecycle $inquiryLifecycle,
    ) {}

    /**
     * Schedule a viewing against a published, available offer.
     *
     * @throws ValidationException gate breaches (friendly 422s)
     * @throws Throwable on database failure
     */
    public function schedule(
        PropertyListing $listing,
        ClientProfile $client,
        Carbon $scheduledAt,
        ?User $escort,
        ?User $actor,
        ?ClientInquiry $inquiry = null,
        ?string $notes = null,
    ): Viewing {
        $this->assertListingBookable($listing);
        $this->assertClientBookable($client);
        $this->assertFuture($scheduledAt);

        if ($escort !== null) {
            $this->assertEscortFree($escort, $scheduledAt);
        }

        return DB::transaction(function () use ($listing, $client, $scheduledAt, $escort, $actor, $inquiry, $notes): Viewing {
            $reference = $this->allocateReference($listing->workspace_id, $listing->branch);

            $viewing = Viewing::query()->create([
                'workspace_id' => $listing->workspace_id,
                'listing_id' => $listing->id,
                'property_id' => $listing->property_id,
                'property_unit_id' => $listing->property_unit_id,
                'client_profile_id' => $client->id,
                'branch_id' => $listing->branch_id,
                'staff_user_id' => $escort?->id,
                'inquiry_id' => $inquiry?->id,
                'viewing_reference' => $reference->reference,
                'scheduled_at' => $scheduledAt,
                'staff_notes' => $notes,
                'status' => ViewingStatus::Scheduled->value,
            ])->refresh();

            $this->record($viewing, null, ViewingStatus::Scheduled, $actor);

            // The originating inquiry converts (§7.3.1) — a lead became a visit.
            if ($inquiry !== null && $inquiry->status !== InquiryStatus::Converted) {
                $this->inquiryLifecycle->convert($inquiry, $actor, 'Booked viewing '.$viewing->viewing_reference);
            }

            return $viewing;
        });
    }

    /**
     * Assign (or re-point) the escort while the visit is open.
     *
     * @throws ValidationException on an escort collision
     */
    public function assignEscort(Viewing $viewing, User $escort, ?User $actor = null): void
    {
        $this->assertEscortFree($escort, $viewing->scheduled_at, $viewing);

        $viewing->forceFill(['staff_user_id' => $escort->id])->save();
    }

    /**
     * scheduled|rescheduled → confirmed.
     */
    public function confirm(Viewing $viewing, ?User $actor = null): void
    {
        $viewing->assertTransitionTo(ViewingStatus::Confirmed);

        $from = $viewing->status;
        $viewing->forceFill(['status' => ViewingStatus::Confirmed])->save();

        $this->record($viewing, $from, ViewingStatus::Confirmed, $actor);
    }

    /**
     * → rescheduled: the future + collision checks apply AGAIN (BR-41/42).
     *
     * @throws ValidationException past time or escort collision
     */
    public function reschedule(Viewing $viewing, Carbon $newTime, ?User $actor = null, ?string $reason = null): void
    {
        $viewing->assertTransitionTo(ViewingStatus::Rescheduled);

        $this->assertFuture($newTime);

        if ($viewing->staff_user_id !== null) {
            $escort = User::query()->whereKey($viewing->staff_user_id)->first();
            if ($escort !== null) {
                $this->assertEscortFree($escort, $newTime, $viewing);
            }
        }

        $from = $viewing->status;
        $viewing->forceFill(['scheduled_at' => $newTime, 'status' => ViewingStatus::Rescheduled])->save();

        $this->record($viewing, $from, ViewingStatus::Rescheduled, $actor, $reason);
    }

    /**
     * → completed: requires the escort (BR-42's evidence rule), stamps
     * completed_at, and enforces the BR-44 feedback minimum atomically —
     * the interested flag at minimum (written as the viewing_feedback row,
     * or already present for a late amendment).
     *
     * @param  array<string, mixed>|null  $feedback  interested|sentiment|comments|ownerSummary
     *
     * @throws ValidationException when no feedback minimum exists
     */
    public function complete(Viewing $viewing, ?User $actor = null, ?Carbon $completedAt = null, ?array $feedback = null): void
    {
        $viewing->assertTransitionTo(ViewingStatus::Completed);

        if ($viewing->staff_user_id === null) {
            throw new InvalidViewingTransition(
                'A viewing cannot be completed without its escort (the staff member who held the visit).',
            );
        }

        $existingFeedback = $viewing->feedback()->first();
        $hasFeedbackMinimum = $existingFeedback !== null
            || (is_array($feedback) && array_key_exists('interested', $feedback) && $feedback['interested'] !== null);

        if (! $hasFeedbackMinimum) {
            // BR-44: the interested flag at minimum — the data-quality gate.
            throw ValidationException::withMessages([
                'feedback' => __('viewings.lifecycle.feedback_required'),
            ]);
        }

        DB::transaction(function () use ($viewing, $actor, $completedAt, $feedback, $existingFeedback): void {
            $from = $viewing->status;
            $viewing->forceFill([
                'status' => ViewingStatus::Completed,
                'completed_at' => $completedAt ?? now(),
            ])->save();

            $this->record($viewing, $from, ViewingStatus::Completed, $actor);

            $this->upsertFeedback($viewing, $feedback ?? [], $actor, $existingFeedback);
        });
    }

    /**
     * Record (or amend) the structured feedback on a COMPLETED viewing —
     * the late-amendment path for complete() flows that already carried
     * the BR-44 minimum. The BR-44 minimum still applies.
     *
     * @param  array<string, mixed>  $feedback  interested|sentiment|comments|ownerSummary
     */
    public function recordFeedback(Viewing $viewing, array $feedback, ?User $actor = null): ViewingFeedback
    {
        if (! array_key_exists('interested', $feedback) || $feedback['interested'] === null) {
            // BR-44: the interested flag at minimum.
            throw ValidationException::withMessages([
                'feedback' => __('viewings.lifecycle.feedback_required'),
            ]);
        }

        $existing = $viewing->feedback()->first();

        return $this->upsertFeedback($viewing, $feedback, $actor, $existing);
    }

    /**
     * → cancelled (reason mandatory).
     *
     * @throws ValidationException empty reason
     */
    public function cancel(Viewing $viewing, ?User $actor, string $reason): void
    {
        $this->assertReason($reason);

        $viewing->assertTransitionTo(ViewingStatus::Cancelled);

        $from = $viewing->status;
        $viewing->forceFill(['status' => ViewingStatus::Cancelled, 'cancellation_reason' => $reason])->save();

        $this->record($viewing, $from, ViewingStatus::Cancelled, $actor, $reason);
    }

    /**
     * → no_show (never counts as a held viewing — BR-43).
     */
    public function markNoShow(Viewing $viewing, ?User $actor = null, ?string $reason = null): void
    {
        $viewing->assertTransitionTo(ViewingStatus::NoShow);

        $from = $viewing->status;
        $viewing->forceFill(['status' => ViewingStatus::NoShow])->save();

        $this->record($viewing, $from, ViewingStatus::NoShow, $actor, $reason);
    }

    // ── Reference allocation ────────────────────────────────────────────────

    /**
     * Allocate the next viewing reference for a workspace
     * (`VW-<segment>-00001` style) from the workspace `viewing` sequence.
     *
     * @throws AllocationFailed
     */
    public function allocateReference(Workspace|int $workspace, ?Branch $branch = null): AllocatedReference
    {
        $segments = (array) config('properties.reference.branch_segments', []);
        $segment = $branch !== null
            ? ($segments[$branch->slug]
                ?? mb_strtoupper(mb_substr($branch->slug, 0, (int) config('properties.reference.segment_fallback_length', 2))))
            : 'XX';

        return $this->allocator->allocate(
            $workspace,
            SequenceType::Viewing,
            (string) config('viewings.reference.viewing_prefix', 'VW-').$segment.'-',
        );
    }

    // ── Gates (internals) ───────────────────────────────────────────────────

    /** BR-40: the offer is live and its property/unit in working order. */
    private function assertListingBookable(PropertyListing $listing): void
    {
        $fresh = $listing->refresh();

        $live = $fresh->publication_status === ListingPublicationStatus::Published
            && $fresh->availability_status === ListingAvailabilityStatus::Available
            && ($fresh->expires_at === null || $fresh->expires_at->isFuture());

        if (! $live) {
            throw ValidationException::withMessages([
                'listing_id' => __('viewings.lifecycle.listing_not_bookable', ['reference' => $fresh->listing_reference]),
            ]);
        }

        $property = Property::query()->withTrashed()->whereKey($fresh->property_id)->first();
        if ($property === null || $property->trashed() || $property->operational_status !== PropertyOperationalStatus::Active) {
            throw ValidationException::withMessages([
                'listing_id' => __('viewings.lifecycle.listing_not_bookable', ['reference' => $fresh->listing_reference]),
            ]);
        }

        $unit = PropertyUnit::query()->withTrashed()->whereKey($fresh->property_unit_id)->first();
        if ($unit === null || $unit->trashed() || $unit->operational_status !== UnitOperationalStatus::Active) {
            throw ValidationException::withMessages([
                'listing_id' => __('viewings.lifecycle.listing_not_bookable', ['reference' => $fresh->listing_reference]),
            ]);
        }
    }

    /** The client must be active and not soft-deleted (AD-07). */
    private function assertClientBookable(ClientProfile $client): void
    {
        $profile = ClientProfile::query()->withTrashed()->whereKey($client->id)->first();

        if ($profile === null || $profile->trashed() || $profile->status !== ClientProfileStatus::Active) {
            throw ValidationException::withMessages([
                'client_profile_id' => __('viewings.lifecycle.client_not_bookable'),
            ]);
        }
    }

    /** BR-41: the time must be in the future (strictly). */
    private function assertFuture(Carbon $when): void
    {
        if ($when->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'scheduled_at' => __('viewings.lifecycle.time_not_future'),
            ]);
        }
    }

    /**
     * BR-42: the escort must be free — no OPEN viewing whose fixed meeting
     * window (config `viewings.duration_minutes`, default 60) intersects
     * the new slot. A viewing never collides with itself.
     */
    private function assertEscortFree(User $escort, ?Carbon $when, ?Viewing $except = null): void
    {
        if ($when === null) {
            return;
        }

        $window = (int) config('viewings.duration_minutes', 60);

        $collision = Viewing::query()
            ->open()
            ->where('staff_user_id', $escort->id)
            ->whereNotNull('scheduled_at')
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->get()
            ->contains(fn (Viewing $other): bool => abs($when->diffInMinutes($other->scheduled_at)) < $window);

        if ($collision) {
            throw ValidationException::withMessages([
                'staff_user_id' => __('viewings.lifecycle.escort_collision', ['window' => $window]),
            ]);
        }
    }

    /**
     * The single feedback record per viewing (UNIQUE(viewing_id)):
     * create-or-update, recorder stamped.
     *
     * @param  array<string, mixed>  $feedback
     */
    private function upsertFeedback(Viewing $viewing, array $feedback, ?User $actor, ?ViewingFeedback $existing): ViewingFeedback
    {
        $attributes = [
            'interested' => $feedback['interested'] ?? ($existing->interested ?? null),
            // Nullsafe on $existing too: a feedback array without a
            // `sentiment` key and no existing row must not crash the upsert.
            'sentiment' => $feedback['sentiment'] ?? $existing?->sentiment?->value,
            'comments' => array_key_exists('comments', $feedback) ? $feedback['comments'] : ($existing->comments ?? null),
            'owner_summary' => array_key_exists('ownerSummary', $feedback) ? $feedback['ownerSummary'] : ($existing->owner_summary ?? null),
        ];

        if ($existing !== null) {
            $existing->forceFill($attributes)->save();

            return $existing->refresh();
        }

        return ViewingFeedback::query()->create(array_merge($attributes, [
            'workspace_id' => $viewing->workspace_id,
            'viewing_id' => $viewing->id,
            'recorded_by_user_id' => $actor !== null ? $actor->id : (int) $viewing->staff_user_id,
        ]));
    }

    /**
     * @throws ValidationException empty reason
     */
    private function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('viewings.lifecycle.reason_required'),
            ]);
        }
    }

    /**
     * One append-only history row per transition.
     */
    private function record(
        Viewing $viewing,
        ?ViewingStatus $from,
        ViewingStatus $to,
        ?User $actor,
        ?string $reason = null,
    ): void {
        ViewingStatusHistory::create([
            'workspace_id' => $viewing->workspace_id,
            'viewing_id' => $viewing->id,
            'old_status' => $from?->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actor?->id,
            'reason' => $reason,
        ]);
    }
}
