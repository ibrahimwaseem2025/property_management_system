<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Services;

use App\Domains\Acquisition\Enums\ApplicationSource;
use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Exceptions\InvalidApplicationTransition;
use App\Domains\Acquisition\Models\ApplicationStatusHistory;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Enums\ClientProfileStatus;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Services\AllocatedReference;
use App\Domains\Property\Services\ReferenceAllocator;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ApplicationLifecycle — the ST-03 state machine for rental applications
 * (Phase R4, FINAL-INTEGRATED-SCHEMA §2.5.5–2.5.6). Every transition:
 *  1. is validated against the approved transition map (illegal moves fail
 *     loudly before anything mutates);
 *  2. writes one append-only application_status_history row;
 *  3. happens through this service — controllers never mutate status.
 *
 * SUBMIT GATES: the client profile is `active` (a soft-deleted profile
 * never submits, AD-07); the listing is `published` AND `available` (a
 * lapsed expires_at refuses too — the R3-D3 search doctrine); the start
 * date is today or later; the duration is inside the term-bounds settings
 * (BR-53, shared with R6); the offered rent is positive and inside the
 * DECIMAL(12,2) ceiling.
 *
 * BR-33 — ONE OPEN APPLICATION per (client, unit): checked here (friendly
 * 422), backed by the partial unique index (identical statement text on
 * both engines, proven by the raw-insert test).
 * BR-32 — the per-client OPEN cap comes from app_settings (UD-07, default
 * 5), enforced with the same friendly 422.
 *
 * THE RESERVATION WALK (§7.3.3): approval stamps the listing `reserved`
 * (R4 owns available→reserved); when the application that holds the
 * reservation is withdrawn or rejected, the offer is RELEASED back to
 * `available` — the inverse half of R4's own walk. `rented`/`available`
 * on activation remain the lease service's (R6).
 *
 * R6 EXCLUSIVITY: `converted_to_lease` is written ONLY by
 * markConverted() on the lease service's call — no mass-assignment path
 * exists (status excluded from fillable) and no other lifecycle method
 * touches it.
 */
class ApplicationLifecycle
{
    public function __construct(
        private readonly ReferenceAllocator $allocator,
        private readonly InquiryLifecycle $inquiryLifecycle,
    ) {}

    /**
     * Submit an application on a published, available listing.
     *
     * @param  array<string, mixed>  $data  source|requestedStartDate|requestedDurationMonths|offeredMonthlyRent|message|assignedTo|inquiry
     *
     * @throws ValidationException on every gate breach (friendly 422s)
     * @throws Throwable on database failure
     */
    public function submit(PropertyListing $listing, ClientProfile $client, array $data): RentalApplication
    {
        $this->assertClientSubmittable($client);
        $this->assertListingSubmittable($listing);

        $startDate = $data['requestedStartDate'] ?? null;
        $durationMonths = $data['requestedDurationMonths'] ?? null;
        $offeredRent = $data['offeredMonthlyRent'] ?? null;

        $this->assertRequestedTerms($startDate, $durationMonths, $offeredRent);

        $this->assertOpenApplicationCap($client);
        $this->assertNoOpenApplicationOnUnit($client, $listing->property_unit_id);

        $branch = $this->branchForListing($listing);

        return DB::transaction(function () use ($listing, $client, $data, $startDate, $durationMonths, $offeredRent, $branch): RentalApplication {
            $reference = $this->allocateReference($listing->workspace_id, $branch);

            $application = RentalApplication::query()->create([
                'workspace_id' => $listing->workspace_id,
                'application_reference' => $reference->reference,
                'listing_id' => $listing->id,
                'property_unit_id' => $listing->property_unit_id,
                'client_profile_id' => $client->id,
                'branch_id' => $branch->id,
                'assigned_to_user_id' => ($data['assignedTo'] ?? null)?->id,
                'source' => ($data['source'] ?? ApplicationSource::ClientPortal->value),
                'requested_start_date' => $startDate,
                'requested_duration_months' => (int) $durationMonths,
                'offered_monthly_rent' => $offeredRent,
                'currency_code' => 'MVR',
                'message' => $data['message'] ?? null,
                'status' => ApplicationStatus::Submitted->value,
                'submitted_at' => now(),
            ])->refresh();

            $this->record($application, null, ApplicationStatus::Submitted, $data['assignedTo'] ?? null);

            // The originating inquiry converts (§7.3.1) — a lead became a
            // formal application.
            if (($data['inquiry'] ?? null) instanceof ClientInquiry) {
                $this->inquiryLifecycle->convert($data['inquiry'], $data['assignedTo'] ?? null, 'Produced rental application '.$application->application_reference);
            }

            return $application;
        });
    }

    /**
     * submitted → under_review (the reviewer takes the case).
     */
    public function beginReview(RentalApplication $application, User $reviewer): void
    {
        $application->assertTransitionTo(ApplicationStatus::UnderReview);

        $from = $application->status;
        $application->forceFill([
            'status' => ApplicationStatus::UnderReview,
            'reviewed_by_user_id' => $reviewer->id,
            'reviewed_at' => now(),
        ])->save();

        $this->record($application, $from, ApplicationStatus::UnderReview, $reviewer);
    }

    /**
     * under_review → additional_information_required (the loop back to the
     * client; the note is mandatory — BR-22's written-notes discipline).
     */
    public function requestInformation(RentalApplication $application, User $reviewer, string $note): void
    {
        $this->assertReason($note);

        $application->assertTransitionTo(ApplicationStatus::AdditionalInformationRequired);

        $from = $application->status;
        $application->forceFill(['status' => ApplicationStatus::AdditionalInformationRequired])->save();

        $this->record($application, $from, ApplicationStatus::AdditionalInformationRequired, $reviewer, $note);
    }

    /**
     * additional_information_required → under_review (the loop resumes).
     */
    public function resumeReview(RentalApplication $application, User $reviewer): void
    {
        $application->assertTransitionTo(ApplicationStatus::UnderReview);

        $from = $application->status;
        $application->forceFill([
            'status' => ApplicationStatus::UnderReview,
            'reviewed_by_user_id' => $reviewer->id,
            'reviewed_at' => now(),
        ])->save();

        $this->record($application, $from, ApplicationStatus::UnderReview, $reviewer);
    }

    /**
     * → approved: the review decision, which stamps the offer `reserved`
     * (§7.3.3 — R4's availability walk). Refused when the offer is no
     * longer available (another applicant's reservation is active).
     */
    public function approve(RentalApplication $application, User $actor, ?string $note = null): void
    {
        $application->assertTransitionTo(ApplicationStatus::Approved);

        $listing = $application->listing()->first();

        if ($listing === null || $listing->availability_status !== ListingAvailabilityStatus::Available) {
            throw new InvalidApplicationTransition(
                'The offer behind this application is no longer available; the application cannot be approved.',
            );
        }

        DB::transaction(function () use ($application, $actor, $note): void {
            $from = $application->status;
            $application->forceFill([
                'status' => ApplicationStatus::Approved,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ])->save();
            $this->record($application, $from, ApplicationStatus::Approved, $actor, $note);

            $this->reserveListing($application->listing()->first(), $actor);
        });
    }

    /**
     * → rejected (the blueprint's not_selected vocabulary when the reason
     * is the unit being leased elsewhere). Reason mandatory.
     *
     * @throws ValidationException empty reason
     */
    public function reject(RentalApplication $application, User $actor, string $reason): void
    {
        $this->assertReason($reason);

        $application->assertTransitionTo(ApplicationStatus::Rejected);

        DB::transaction(function () use ($application, $actor, $reason): void {
            $heldReservation = $application->isOpen();

            $from = $application->status;
            $application->forceFill([
                'status' => ApplicationStatus::Rejected,
                'decision_reason' => $reason,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ])->save();
            $this->record($application, $from, ApplicationStatus::Rejected, $actor, $reason);

            if ($heldReservation) {
                $this->releaseListingReservation($application->listing, $actor, 'Application '.$application->application_reference.' '.$from->value.': '.$reason);
            }
        });
    }

    /**
     * → withdrawn while open (BR-36 — the client's exit; R6 refuses it
     * once the lease walk has begun). Releases the reservation the
     * application held, if any.
     */
    public function withdraw(RentalApplication $application, ?User $actor, ?string $reason = null): void
    {
        if (! $application->isOpen()) {
            throw new InvalidApplicationTransition(
                "An application in status '{$application->status->value}' cannot be withdrawn.",
            );
        }

        $from = $application->status;

        DB::transaction(function () use ($application, $actor, $reason, $from): void {
            $application->forceFill([
                'status' => ApplicationStatus::Withdrawn,
                'decision_reason' => $reason,
            ])->save();
            $this->record($application, $from, ApplicationStatus::Withdrawn, $actor, $reason);

            if ($from === ApplicationStatus::Approved) {
                $this->releaseListingReservation($application->listing, $actor, 'Application '.$application->application_reference.' withdrawn: '.($reason ?? 'no reason given'));
            }
        });
    }

    // ── R6 exclusivity (the lease service's writers) ────────────────────────

    /**
     * → converted_to_lease. Called ONLY by the lease service when its lease
     * activates (R6 owns this write; the transition map does not reach it).
     */
    public function markConverted(RentalApplication $application, ?User $actor): void
    {
        $from = $application->status;
        $application->forceFill(['status' => ApplicationStatus::ConvertedToLease])->save();

        $this->record($application, $from, ApplicationStatus::ConvertedToLease, $actor, 'Lease activation');
    }

    /**
     * BR-35 / the lease service's not-selected vocabulary: when the lease
     * service resolves the unit (activation sweeps the remaining open
     * applications; a cancelled lease releases its own), the application
     * becomes `rejected`. The write is R6-exclusive — the ST-03 map cannot
     * reach rejected from approved, and no staff path may. When the
     * application still HELD the unit's reservation (the cancelled-lease
     * case) the reservation releases; at activation the offer already
     * flipped `rented` (R6's own write) and the release guard is a no-op.
     */
    public function markNotSelected(RentalApplication $application, User $actor, string $reason): void
    {
        $this->assertReason($reason);

        if (! $application->isOpen()) {
            return; // already terminal — nothing to sweep
        }

        $from = $application->status;
        $application->forceFill([
            'status' => ApplicationStatus::Rejected,
            'decision_reason' => $reason,
        ])->save();

        $this->record($application, $from, ApplicationStatus::Rejected, $actor, $reason);

        if ($from === ApplicationStatus::Approved) {
            $this->releaseListingReservation(
                $application->listing()->first(),
                $actor,
                'Application '.$application->application_reference.' not selected: '.$reason,
            );
        }
    }

    // ── Gates (internals) ───────────────────────────────────────────────────

    /** The client must be active and not soft-deleted (AD-07). */
    private function assertClientSubmittable(ClientProfile $client): void
    {
        $profile = ClientProfile::query()->withTrashed()->whereKey($client->id)->first();

        if ($profile === null || $profile->trashed()) {
            throw ValidationException::withMessages([
                'client_profile_id' => __('acquisition.application.client_missing'),
            ]);
        }

        if ($profile->status !== ClientProfileStatus::Active) {
            throw ValidationException::withMessages([
                'client_profile_id' => __('acquisition.application.client_inactive', ['status' => $profile->status->value]),
            ]);
        }
    }

    /**
     * The listing must be a live offer: published + available, and the
     * offer window still open (the R3-D3 search doctrine).
     */
    private function assertListingSubmittable(PropertyListing $listing): void
    {
        $fresh = $listing->refresh();

        $live = $fresh->publication_status === ListingPublicationStatus::Published
            && $fresh->availability_status === ListingAvailabilityStatus::Available
            && ($fresh->expires_at === null || $fresh->expires_at->isFuture());

        if (! $live) {
            throw ValidationException::withMessages([
                'listing_id' => __('acquisition.application.listing_not_live', [
                    'reference' => $fresh->listing_reference,
                ]),
            ]);
        }
    }

    /** The application rides the listing's branch (BR-08/BR-34 lane). */
    private function branchForListing(PropertyListing $listing): Branch
    {
        $branch = Branch::query()->whereKey($listing->branch_id)->first();

        if ($branch === null) {
            throw ValidationException::withMessages([
                'branch_id' => __('acquisition.lifecycle.branch_required'),
            ]);
        }

        return $branch;
    }

    /**
     * The requested terms: start ≥ today, duration inside the settings
     * bounds (BR-53 — shared with the R6 lease service), offered rent
     * positive and inside the DECIMAL(12,2) ceiling.
     */
    private function assertRequestedTerms(mixed $startDate, mixed $durationMonths, mixed $offeredRent): void
    {
        $parsedStart = is_string($startDate) && trim($startDate) !== ''
            ? Carbon::parse($startDate)->startOfDay()
            : null;

        if ($parsedStart === null || $parsedStart->lt(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'requested_start_date' => __('acquisition.application.start_date_invalid'),
            ]);
        }

        $minMonths = (int) AppSetting::current()->min_lease_term_months;
        $maxMonths = (int) AppSetting::current()->max_lease_term_months;

        if (! is_numeric($durationMonths) || (int) $durationMonths < $minMonths || (int) $durationMonths > $maxMonths) {
            throw ValidationException::withMessages([
                'requested_duration_months' => __('acquisition.application.duration_out_of_bounds', [
                    'min' => $minMonths,
                    'max' => $maxMonths,
                ]),
            ]);
        }

        if ($offeredRent !== null) {
            if (! is_numeric($offeredRent) || (float) $offeredRent <= 0) {
                throw ValidationException::withMessages([
                    'offered_monthly_rent' => __('acquisition.application.offered_rent_positive'),
                ]);
            }

            if ((float) $offeredRent > 9999999999.99) {
                throw ValidationException::withMessages([
                    'offered_monthly_rent' => __('acquisition.application.offered_rent_ceiling'),
                ]);
            }
        }
    }

    /** BR-32: the client's open-application cap from app_settings. */
    private function assertOpenApplicationCap(ClientProfile $client): void
    {
        $cap = (int) AppSetting::current()->max_open_applications_per_client;

        $open = RentalApplication::query()
            ->where('client_profile_id', $client->id)
            ->open()
            ->count();

        if ($open >= $cap) {
            throw ValidationException::withMessages([
                'client_profile_id' => __('acquisition.application.open_cap_reached', ['cap' => $cap]),
            ]);
        }
    }

    /** BR-33 (service layer): one OPEN application per (client, unit). */
    private function assertNoOpenApplicationOnUnit(ClientProfile $client, int $unitId): void
    {
        $exists = RentalApplication::query()
            ->where('client_profile_id', $client->id)
            ->where('property_unit_id', $unitId)
            ->open()
            ->exists();

        if ($exists) {
            // Friendly 422 — the partial unique index is the engine-level
            // backstop (raw-insert proven); this is the human-readable path.
            throw ValidationException::withMessages([
                'listing_id' => __('acquisition.application.open_application_exists'),
            ]);
        }
    }

    /**
     * The reservation walk: available → reserved, documented in the
     * listing history (R4 owns this pair's first half).
     */
    private function reserveListing(PropertyListing $listing, ?User $actor): void
    {
        if ($listing->availability_status !== ListingAvailabilityStatus::Available) {
            return; // already reserved (or beyond) — nothing to do
        }

        $from = $listing->availability_status;
        $listing->forceFill(['availability_status' => ListingAvailabilityStatus::Reserved])->save();

        ListingStatusHistory::create([
            'workspace_id' => $listing->workspace_id,
            'listing_id' => $listing->id,
            'old_status' => $from->value,
            'new_status' => ListingAvailabilityStatus::Reserved->value,
            'changed_by_user_id' => $actor?->id,
            'reason' => 'Reserved for an approved application',
        ]);
    }

    /**
     * The reservation release: reserved → available when the application
     * that held it dies. The inverse half of R4's own walk — `rented`/
     * `available` on ACTIVATION remain untouched (R6's lockdown).
     */
    private function releaseListingReservation(?PropertyListing $listing, ?User $actor, string $reason): void
    {
        if ($listing === null || $listing->availability_status !== ListingAvailabilityStatus::Reserved) {
            return;
        }

        $from = $listing->availability_status;
        $listing->forceFill(['availability_status' => ListingAvailabilityStatus::Available])->save();

        ListingStatusHistory::create([
            'workspace_id' => $listing->workspace_id,
            'listing_id' => $listing->id,
            'old_status' => $from->value,
            'new_status' => ListingAvailabilityStatus::Available->value,
            'changed_by_user_id' => $actor?->id,
            'reason' => $reason,
        ]);
    }

    /**
     * @throws ValidationException empty reason
     */
    private function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('acquisition.application.reason_required'),
            ]);
        }
    }

    /**
     * @throws AllocationFailed
     */
    private function allocateReference(Workspace|int $workspace, Branch $branch): AllocatedReference
    {
        return $this->allocator->allocate(
            $workspace,
            SequenceType::Application,
            (string) config('acquisition.reference.application_prefix', 'APP-').$this->branchSegment($branch).'-',
        );
    }

    private function branchSegment(?Branch $branch): string
    {
        if ($branch === null) {
            return 'XX';
        }

        $segments = (array) config('properties.reference.branch_segments', []);

        return $segments[$branch->slug]
            ?? mb_strtoupper(mb_substr($branch->slug, 0, (int) config('properties.reference.segment_fallback_length', 2)));
    }

    /**
     * One append-only history row per transition.
     */
    private function record(
        RentalApplication $application,
        ?ApplicationStatus $from,
        ApplicationStatus $to,
        ?User $actor,
        ?string $reason = null,
    ): void {
        ApplicationStatusHistory::create([
            'workspace_id' => $application->workspace_id,
            'application_id' => $application->id,
            'old_status' => $from?->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actor?->id,
            'reason' => $reason,
        ]);
    }
}
