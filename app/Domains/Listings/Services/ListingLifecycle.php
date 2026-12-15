<?php

declare(strict_types=1);

namespace App\Domains\Listings\Services;

use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Exceptions\InvalidListingTransition;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Enums\OwnerProfileStatus;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\PropertyOperationalStatus;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Enums\UnitOperationalStatus;
use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Services\AllocatedReference;
use App\Domains\Property\Services\ReferenceAllocator;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ListingLifecycle — the publication state machine for property listings
 * (Phase R3, FINAL-INTEGRATED-SCHEMA §2.4.1). Every transition:
 *  1. is validated against the approved transition map (illegal moves fail
 *     LOUDLY before anything mutates);
 *  2. re-checks the publication gate where the roadmap demands it
 *     (publish / re-publish);
 *  3. writes one append-only listing_status_history row;
 *  4. happens through this service — controllers never mutate status.
 *
 * THE PUBLISH GATE (§2.4.1 invariant): a listing may go live only when
 *   - the property is approved and operationally active (existence = approval,
 *     R2; retired/maintenance properties host no new offers),
 *   - the ownership for the listing's owner is CURRENT (valid_from ≤ today
 *     < valid_until or open-ended),
 *   - the unit's operational_status = `active` and it is not soft-deleted,
 *   - the owner profile is `active` and not soft-deleted.
 *
 * THE AVAILABILITY LOCKDOWN (§7.2 + roadmap §R3): `rented`/`available` are
 * written ONLY by the lease service in R6, `reserved` by the application
 * service in R4 — this service exposes NO availability setter and the
 * column is not mass-assignable. The demo seeder stamps its reserved row
 * via forceFill and documents it in the history (R3-D6).
 *
 * Expiry is a scheduled transition (system rows carry no actor).
 */
class ListingLifecycle
{
    public function __construct(
        private readonly ReferenceAllocator $allocator,
    ) {}

    // ── Publication transitions ─────────────────────────────────────────────

    /**
     * Publish (draft | pending_approval | suspended | expired → published).
     * The gate is checked on EVERY round — a suspended or expired offer
     * whose ownership/condition changed meanwhile is refused.
     *
     * @throws InvalidListingTransition illegal move or gate failure
     * @throws Throwable any database failure (everything rolls back)
     */
    public function publish(PropertyListing $listing, User $actor): void
    {
        $listing->assertTransitionTo(ListingPublicationStatus::Published);

        DB::transaction(function () use ($listing, $actor): void {
            $this->assertPublishable($listing);

            $from = $listing->publication_status;

            $listing->forceFill([
                'publication_status' => ListingPublicationStatus::Published,
                'published_at' => now(),
                'approved_by_user_id' => $actor->id,
            ])->save();

            $this->record($listing, $from, ListingPublicationStatus::Published, $actor);
        });
    }

    /**
     * Suspend a live offer (published → suspended) — moderator action with
     * a mandatory owner-facing reason.
     *
     * @throws InvalidListingTransition
     * @throws ValidationException empty reason
     */
    public function suspend(PropertyListing $listing, User $actor, string $reason): void
    {
        $this->assertReason($reason);

        $listing->assertTransitionTo(ListingPublicationStatus::Suspended);

        DB::transaction(function () use ($listing, $actor, $reason): void {
            $from = $listing->publication_status;

            $listing->forceFill(['publication_status' => ListingPublicationStatus::Suspended])->save();

            $this->record($listing, $from, ListingPublicationStatus::Suspended, $actor, $reason);
        });
    }

    /**
     * Withdraw from any non-terminal state (owner's "hide or deactivate"
     * story, owner-dashboard FR) — reason mandatory, withdrawal terminal.
     *
     * @throws InvalidListingTransition
     * @throws ValidationException empty reason
     */
    public function withdraw(PropertyListing $listing, ?User $actor, string $reason): void
    {
        $this->assertReason($reason);

        $listing->assertTransitionTo(ListingPublicationStatus::Withdrawn);

        DB::transaction(function () use ($listing, $actor, $reason): void {
            $from = $listing->publication_status;

            $listing->forceFill(['publication_status' => ListingPublicationStatus::Withdrawn])->save();

            $this->record($listing, $from, ListingPublicationStatus::Withdrawn, $actor, $reason);
        });
    }

    /**
     * Expire (published | suspended → expired) — the scheduled offer-end
     * transition; the actor is NULL for system runs, the reason optional.
     *
     * @throws InvalidListingTransition
     */
    public function expire(PropertyListing $listing, ?User $actor = null, ?string $reason = null): void
    {
        $listing->assertTransitionTo(ListingPublicationStatus::Expired);

        DB::transaction(function () use ($listing, $actor, $reason): void {
            $from = $listing->publication_status;

            $listing->forceFill(['publication_status' => ListingPublicationStatus::Expired])->save();

            $this->record($listing, $from, ListingPublicationStatus::Expired, $actor, $reason);
        });
    }

    // ── The publish gate ────────────────────────────────────────────────────

    /**
     * The §2.4.1 invariant, checked at the service boundary: property
     * approved (active), ownership valid, unit `active`, owner `active`.
     *
     * @throws InvalidListingTransition on the first failing condition
     */
    public function assertPublishable(PropertyListing $listing): void
    {
        $this->assertPropertyListable($listing);
        $this->assertUnitUsable($listing);
        $this->assertOwnershipValid($listing);
        $this->assertOwnerActive($listing);
    }

    // ── Reference allocation ────────────────────────────────────────────────

    /**
     * Allocate the next listing reference for a workspace
     * (`LST-ML-00001` style): `LST-` + the branch's short segment + the
     * zero-padded workspace_sequence value. Branch segments are the
     * properties configuration (one branch vocabulary across the domain).
     *
     * @throws AllocationFailed
     */
    public function allocateReference(Workspace|int $workspace, Branch $branch): AllocatedReference
    {
        $segments = (array) config('properties.reference.branch_segments', []);
        $segment = $segments[$branch->slug]
            ?? mb_strtoupper(mb_substr($branch->slug, 0, (int) config('properties.reference.segment_fallback_length', 2)));

        return $this->allocator->allocate(
            $workspace,
            SequenceType::Listing,
            (string) config('listings.reference.listing_prefix', 'LST-').$segment.'-',
        );
    }

    // ── Gates (internals) ───────────────────────────────────────────────────

    /**
     * "The property is approved": a property row exists ONLY through the
     * R2 approval transaction, so existence is approval — but a retired or
     * maintenance-conditioned asset hosts no NEW offer.
     */
    private function assertPropertyListable(PropertyListing $listing): void
    {
        $property = Property::query()
            ->withTrashed()
            ->whereKey($listing->property_id)
            ->first();

        if ($property === null || $property->trashed()) {
            throw new InvalidListingTransition(
                'The property behind this listing no longer exists (AD-07); publication is blocked.',
            );
        }

        if ($property->operational_status !== PropertyOperationalStatus::Active) {
            throw new InvalidListingTransition(
                "The property is '{$property->operational_status->value}'; only an active property can host a published listing.",
            );
        }
    }

    /** The unit must be in working order — a retired/unmaintained unit cannot be let. */
    private function assertUnitUsable(PropertyListing $listing): void
    {
        $unit = PropertyUnit::query()
            ->withTrashed()
            ->whereKey($listing->property_unit_id)
            ->first();

        if ($unit === null || $unit->trashed()) {
            throw new InvalidListingTransition(
                'The unit behind this listing no longer exists (AD-07); publication is blocked.',
            );
        }

        if ($unit->operational_status !== UnitOperationalStatus::Active) {
            throw new InvalidListingTransition(
                "The unit is '{$unit->operational_status->value}'; publication is blocked until it is back to active.",
            );
        }
    }

    /**
     * The ownership for the listing's owner must be CURRENT: started on or
     * before today and either open-ended or ending today or later (mirrors
     * PropertyOwnership::isCurrent(), plus the valid_from bound — a share
     * that begins tomorrow is not yet a share). Day boundaries are
     * compared as DATETIME strings: Laravel stores date-cast columns as
     * `Y-m-d H:i:s` on SQLite and as DATE on PostgreSQL — `date` vs
     * timestamp comparisons resolve correctly on both engines, while a
     * bare date string would fail lexicographically on SQLite.
     */
    private function assertOwnershipValid(PropertyListing $listing): void
    {
        $dayStart = now()->startOfDay();
        $dayEnd = now()->endOfDay();

        $exists = PropertyOwnership::query()
            ->where('workspace_id', $listing->workspace_id)
            ->where('property_id', $listing->property_id)
            ->where('owner_profile_id', $listing->owner_profile_id)
            ->where('valid_from', '<=', $dayEnd)
            ->where(fn ($query) => $query
                ->whereNull('valid_until')
                ->orWhere('valid_until', '>=', $dayStart))
            ->exists();

        if (! $exists) {
            throw new InvalidListingTransition(
                'No current ownership record backs this listing for its owner; publication is blocked.',
            );
        }
    }

    /** The owner profile must be active and not soft-deleted (AD-07; BR-14's profile checks, without the submission-phone rule). */
    private function assertOwnerActive(PropertyListing $listing): void
    {
        $profile = OwnerProfile::query()
            ->withTrashed()
            ->whereKey($listing->owner_profile_id)
            ->first();

        if ($profile === null || $profile->trashed()) {
            throw new InvalidListingTransition(
                'The owner profile behind this listing no longer exists (AD-07); publication is blocked.',
            );
        }

        if ($profile->status !== OwnerProfileStatus::Active) {
            throw new InvalidListingTransition(
                "The owner profile is '{$profile->status->value}'; publication is blocked until it is active.",
            );
        }
    }

    /**
     * @throws ValidationException empty reason
     */
    private function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('listings.lifecycle.reason_required'),
            ]);
        }
    }

    /**
     * One append-only history row per transition.
     */
    private function record(
        PropertyListing $listing,
        ListingPublicationStatus $from,
        ListingPublicationStatus $to,
        ?User $actor,
        ?string $reason = null,
    ): void {
        ListingStatusHistory::create([
            'workspace_id' => $listing->workspace_id,
            'listing_id' => $listing->id,
            'old_status' => $from->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actor?->id,
            'reason' => $reason,
        ]);
    }
}
