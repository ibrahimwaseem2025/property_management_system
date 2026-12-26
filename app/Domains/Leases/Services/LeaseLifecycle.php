<?php

declare(strict_types=1);

namespace App\Domains\Leases\Services;

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Finance\Services\DepositService;
use App\Domains\Finance\Services\ScheduleGenerator;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Exceptions\InvalidLeaseTransition;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseParty;
use App\Domains\Leases\Models\LeaseStatusHistory;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Profiles\Enums\ClientProfileStatus;
use App\Domains\Profiles\Enums\OwnerProfileStatus;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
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
 * LeaseLifecycle — the ST-05 state machine for leases (Phase R6, FINAL-
 * INTEGRATED-SCHEMA §2.7.1–2.7.2, business rules BR-50/51/52/55/56/57/58/59/85).
 * Every transition validates against the approved map, writes one
 * append-only history row and happens through this service — controllers
 * never mutate status.
 *
 * VOCABULARY MAPPING (§11): the blueprint's `pending_approval` state is
 * carried by the draft row's approved_by/at columns (BR-52) — approve()
 * stamps the columns while the status stays `draft`;
 * sendForSignatures() (the freeze) moves draft → awaiting_signatures and
 * refuses to run without the stamp.
 *
 * THE ACTIVATION TRANSACTION (BR-57, R6-owned writes): lease `active` +
 * activated_at + the unit's listing `rented` (with an availability history
 * row) + the lease's application `converted_to_lease` (R6's exclusive
 * write, through ApplicationLifecycle) + the remaining open applications
 * on the unit `rejected` with the not-selected reason (BR-35). The
 * security-deposit row and the advance/first rent schedules are R7's
 * financial ledger (tables owned by R7) — this transaction is the
 * documented seam (deviation R6-D1).
 *
 * THE END DATE (BR-53): end_date = start_date + term_months − 1 day,
 * month-aligned WITHOUT overflow (a January 31 start clamps to February's
 * last day). The service computes it; the app validates.
 */
class LeaseLifecycle
{
    public function __construct(
        private readonly ReferenceAllocator $allocator,
        private readonly ApplicationLifecycle $applicationLifecycle,
        private readonly ContractGenerator $contractGenerator,
        private readonly ScheduleGenerator $scheduleGenerator,
        private readonly DepositService $depositService,
    ) {}

    // ── Drafting ────────────────────────────────────────────────────────────

    /**
     * Draft a lease from an APPROVED application (BR-50): the listing must
     * not be rented, the owner and client profiles active. The principal
     * pair lives on the row; extra parties ride lease_parties.
     *
     * @param  array<string, mixed>  $terms  startDate|durationMonths|monthlyRent|advanceAmount|securityDepositAmount|paymentFrequency|councilRegistrationRef|parties
     *
     * @throws ValidationException gate/term breaches (friendly 422s)
     * @throws Throwable on database failure
     */
    public function draftFromApplication(RentalApplication $application, User $executingStaff, array $terms): Lease
    {
        $this->assertApplicationLeasable($application);
        $this->assertPartiesLeasable($application);

        $startDate = $terms['startDate'] ?? null;
        $durationMonths = $terms['durationMonths'] ?? null;

        $this->assertTermBounds($startDate, $durationMonths);

        $monthlyRent = (string) ($terms['monthlyRent'] ?? $application->offered_monthly_rent ?? $application->listing->monthly_rent);

        return DB::transaction(function () use ($application, $executingStaff, $terms, $startDate, $durationMonths, $monthlyRent): Lease {
            $reference = $this->allocateReference($application->workspace_id, $application->branch);

            $lease = Lease::query()->create([
                'workspace_id' => $application->workspace_id,
                'lease_reference' => $reference->reference,
                'application_id' => $application->id,
                'property_id' => $application->listing->property_id,
                'property_unit_id' => $application->property_unit_id,
                'owner_profile_id' => $application->listing->owner_profile_id,
                'client_profile_id' => $application->client_profile_id,
                'branch_id' => $application->branch_id,
                'executing_staff_user_id' => $executingStaff->id,
                'start_date' => $startDate,
                'end_date' => $this->computeEndDate(Carbon::parse($startDate), (int) $durationMonths)->toDateString(),
                'duration_months' => (int) $durationMonths,
                'monthly_rent' => $monthlyRent,
                'advance_amount' => (string) ($terms['advanceAmount'] ?? '0.00'),
                'security_deposit_amount' => (string) ($terms['securityDepositAmount'] ?? '0.00'),
                'currency_code' => 'MVR',
                'payment_frequency' => $terms['paymentFrequency'] ?? 'monthly',
                'council_registration_ref' => $terms['councilRegistrationRef'] ?? null,
                'status' => LeaseStatus::Draft->value,
            ])->refresh();

            $this->record($lease, null, LeaseStatus::Draft, $executingStaff, 'Lease drafted from application '.$application->application_reference);

            // Additional parties (guarantors, co-tenants, co-owners). Each
            // entry may carry the profile as a MODEL or as an id.
            foreach ((array) ($terms['parties'] ?? []) as $party) {
                $ownerParty = $party['ownerProfile'] ?? $party['owner_profile_id'] ?? null;
                $clientParty = $party['clientProfile'] ?? $party['client_profile_id'] ?? null;

                LeaseParty::query()->create([
                    'workspace_id' => $lease->workspace_id,
                    'lease_id' => $lease->id,
                    'owner_profile_id' => $ownerParty instanceof OwnerProfile ? $ownerParty->id : $ownerParty,
                    'client_profile_id' => $clientParty instanceof ClientProfile ? $clientParty->id : $clientParty,
                    'party_role' => $party['role'] ?? 'co_tenant',
                ]);
            }

            return $lease;
        });
    }

    /**
     * Draft a RENEWAL successor (BR-59): a fresh lease chained to its
     * predecessor via renewed_from_lease_id; the predecessor is never
     * edited. The successor stays `draft` until its own walk completes —
     * and BR-54 still forbids two LIVE leases on the unit (the
     * predecessor must expire/terminate before the successor reaches
     * awaiting_signatures).
     *
     * @param  array<string, mixed>  $terms
     *
     * @throws ValidationException term breaches
     * @throws InvalidLeaseTransition non-active predecessor lease
     */
    public function draftRenewal(Lease $predecessor, User $executingStaff, array $terms): Lease
    {
        if ($predecessor->status !== LeaseStatus::Active) {
            throw new InvalidLeaseTransition(
                "A renewal can only be drafted from an ACTIVE lease (this one is '{$predecessor->status->value}').",
            );
        }

        $startDate = $terms['startDate'] ?? $predecessor->end_date->addDay()->toDateString();
        $durationMonths = $terms['durationMonths'] ?? $predecessor->duration_months;

        $this->assertTermBounds($startDate, $durationMonths);

        return DB::transaction(function () use ($predecessor, $executingStaff, $terms, $startDate, $durationMonths): Lease {
            $reference = $this->allocateReference($predecessor->workspace_id, $predecessor->branch);

            $lease = Lease::query()->create([
                'workspace_id' => $predecessor->workspace_id,
                'lease_reference' => $reference->reference,
                'application_id' => null,
                'property_id' => $predecessor->property_id,
                'property_unit_id' => $predecessor->property_unit_id,
                'owner_profile_id' => $predecessor->owner_profile_id,
                'client_profile_id' => $predecessor->client_profile_id,
                'branch_id' => $predecessor->branch_id,
                'executing_staff_user_id' => $executingStaff->id,
                'renewed_from_lease_id' => $predecessor->id,
                'start_date' => $startDate,
                'end_date' => $this->computeEndDate(Carbon::parse($startDate), (int) $durationMonths)->toDateString(),
                'duration_months' => (int) $durationMonths,
                'monthly_rent' => (string) ($terms['monthlyRent'] ?? $predecessor->monthly_rent),
                'advance_amount' => (string) ($terms['advanceAmount'] ?? '0.00'),
                'security_deposit_amount' => (string) ($terms['securityDepositAmount'] ?? $predecessor->security_deposit_amount),
                'currency_code' => $predecessor->currency_code,
                'payment_frequency' => $terms['paymentFrequency'] ?? $predecessor->payment_frequency,
                'council_registration_ref' => $terms['councilRegistrationRef'] ?? null,
                'status' => LeaseStatus::Draft->value,
            ])->refresh();

            $this->record($lease, null, LeaseStatus::Draft, $executingStaff, 'Renewal of '.$predecessor->lease_reference);

            return $lease;
        });
    }

    // ── Approval + freeze (BR-52 / BR-55) ───────────────────────────────────

    /**
     * BR-52: stamp the manager approval onto the draft (approved_by/at).
     * Four-eyes: the approver may not be the executing staff (UD-06).
     */
    public function approve(Lease $lease, User $manager): void
    {
        if ($lease->status !== LeaseStatus::Draft) {
            throw new InvalidLeaseTransition(
                "Only a draft lease can be approved (this one is '{$lease->status->value}').",
            );
        }

        if ((int) $lease->executing_staff_user_id === (int) $manager->id) {
            throw new InvalidLeaseTransition(
                'The executing staff cannot approve their own lease (four-eyes, UD-06).',
            );
        }

        $lease->forceFill([
            'approved_by_user_id' => $manager->id,
            'approved_at' => now(),
        ])->save();
    }

    /**
     * The terms freeze: draft → awaiting_signatures. Requires the BR-52
     * stamp, generates document v1 (ContractGenerator: terms snapshot +
     * SHA-256 + kit file system) and creates the pending signature
     * placeholders for both parties. BR-54: the unit must be free of any
     * other LIVE lease.
     *
     * @throws ValidationException BR-54 breach (friendly 422)
     */
    public function sendForSignatures(Lease $lease, User $actor): void
    {
        if ($lease->approved_by_user_id === null) {
            throw new InvalidLeaseTransition(
                'The lease cannot go out for signatures before the manager approval (BR-52).',
            );
        }

        $lease->assertTransitionTo(LeaseStatus::AwaitingSignatures);

        $liveConflict = Lease::query()
            ->live()
            ->where('property_unit_id', $lease->property_unit_id)
            ->whereKeyNot($lease->id)
            ->exists();

        if ($liveConflict) {
            // Friendly 422 — the partial unique index is the engine-level
            // backstop; this is the human-readable path.
            throw ValidationException::withMessages([
                'property_unit_id' => __('leases.lifecycle.live_lease_exists'),
            ]);
        }

        DB::transaction(function () use ($lease, $actor): void {
            $from = $lease->status;
            $lease->forceFill(['status' => LeaseStatus::AwaitingSignatures, 'generated_at' => now()])->save();

            // Document v1 + the pending signature placeholders for both
            // parties. Issuing FREEZES the version (is_final — the bytes
            // and the hash are locked the moment they go out for
            // signatures; a terms change is always a new version, BR-55).
            $document = $this->contractGenerator->generate($lease->refresh(), $actor);
            $document->forceFill(['is_final' => true])->save();

            $this->record($lease, $from, LeaseStatus::AwaitingSignatures, $actor, 'Terms frozen; document v1 issued for signatures');
        });
    }

    /**
     * BR-55: a terms change is always a NEW version — the pending
     * signatures of the superseded documents are VOIDED and the lease
     * returns to `draft` (re-approval required). Legal from draft,
     * awaiting_signatures and partially_signed.
     *
     * @param  array<string, mixed>  $terms  monthlyRent|advanceAmount|securityDepositAmount|durationMonths|startDate
     */
    public function reviseTerms(Lease $lease, User $actor, array $terms): void
    {
        $legal = in_array($lease->status->value, [
            LeaseStatus::Draft->value,
            LeaseStatus::AwaitingSignatures->value,
            LeaseStatus::PartiallySigned->value,
        ], true);

        if (! $legal) {
            throw new InvalidLeaseTransition(
                "The terms of a '{$lease->status->value}' lease can no longer be revised.",
            );
        }

        DB::transaction(function () use ($lease, $actor, $terms): void {
            $from = $lease->status;

            // Apply the term changes (the snapshot rides the new version).
            $update = [];

            if (isset($terms['monthlyRent'])) {
                $update['monthly_rent'] = (string) $terms['monthlyRent'];
            }
            if (isset($terms['advanceAmount'])) {
                $update['advance_amount'] = (string) $terms['advanceAmount'];
            }
            if (isset($terms['securityDepositAmount'])) {
                $update['security_deposit_amount'] = (string) $terms['securityDepositAmount'];
            }

            if (isset($terms['durationMonths'], $terms['startDate'])) {
                $this->assertTermBounds($terms['startDate'], $terms['durationMonths']);
                $update['start_date'] = $terms['startDate'];
                $update['duration_months'] = (int) $terms['durationMonths'];
                $update['end_date'] = $this->computeEndDate(Carbon::parse($terms['startDate']), (int) $terms['durationMonths'])->toDateString();
            }

            if ($update !== []) {
                $lease->forceFill($update)->save();
            }

            // New version (v_next) — the generation voids the superseded
            // version's signatures inside the ContractGenerator.
            $this->contractGenerator->generate($lease->refresh(), $actor);

            // Back to draft: approval must be re-stamped (BR-55).
            if ($lease->status !== LeaseStatus::Draft) {
                $lease->forceFill(['status' => LeaseStatus::Draft])->save();
                $this->record($lease, $from, LeaseStatus::Draft, $actor, 'Terms revised — version up, signatures voided, back to draft');
            } else {
                $this->record($lease, $from, LeaseStatus::Draft, $actor, 'Terms revised on draft');
            }
        });
    }

    // ── Contract generation (BR-55) ─────────────────────────────────────────

    /**
     * Generate the NEXT contract version directly (the send-for-signatures
     * walk issues v1; revisions and re-issues ride this entry point). The
     * ContractGenerator owns the snapshot, the bytes, the hash and the
     * placeholder rows.
     *
     * @throws ValidationException when the lease is not in a generable state
     */
    public function generateContract(Lease $lease, User $actor): LeaseDocument
    {
        return $this->contractGenerator->generate($lease, $actor);
    }

    // ── Activation (BR-56 / BR-57) ──────────────────────────────────────────

    /**
     * The activation transaction. Gate: fully_signed_at (both parties
     * signed the SAME final version — BR-56). Single activation is
     * guaranteed by the conditional status guard inside the transaction.
     *
     * @throws InvalidLeaseTransition unsigned lease, or a concurrent second activation
     * @throws Throwable (everything rolls back — the atomicity test proves it)
     */
    public function activate(Lease $lease, User $actor): void
    {
        if ($lease->fully_signed_at === null) {
            throw new InvalidLeaseTransition(
                'The lease cannot activate before both parties signed the current version (BR-56).',
            );
        }

        $lease->assertTransitionTo(LeaseStatus::Active);

        DB::transaction(function () use ($lease, $actor): void {
            $from = $lease->status;

            // Conditional guard: only ONE writer may move it to active.
            $claimed = Lease::query()
                ->withoutGlobalScope('workspace')
                ->whereKey($lease->id)
                ->whereIn('status', [LeaseStatus::AwaitingSignatures->value, LeaseStatus::PartiallySigned->value])
                ->update([
                    'status' => LeaseStatus::Active->value,
                    'activated_at' => now(),
                ]);

            if ($claimed !== 1) {
                throw new InvalidLeaseTransition('The lease has already been activated (single activation).');
            }

            $lease->refresh();

            // The unit's live offer flips to `rented` (R6's exclusive write).
            $listing = $lease->listing();
            if ($listing !== null && $listing->availability_status !== ListingAvailabilityStatus::Rented) {
                $listingFrom = $listing->availability_status;
                $listing->forceFill(['availability_status' => ListingAvailabilityStatus::Rented])->save();

                ListingStatusHistory::create([
                    'workspace_id' => $listing->workspace_id,
                    'listing_id' => $listing->id,
                    'old_status' => $listingFrom->value,
                    'new_status' => ListingAvailabilityStatus::Rented->value,
                    'changed_by_user_id' => $actor->id,
                    'reason' => 'Lease '.$lease->lease_reference.' activated',
                ]);
            }

            // The lease's own application converts (R6's exclusive write).
            $application = $lease->application()->first();
            if ($application !== null && $application->status !== ApplicationStatus::ConvertedToLease) {
                $this->applicationLifecycle->markConverted($application, $actor);
            }

            // BR-35: the remaining open applications on the unit become
            // rejected (the blueprint's not_selected, mapped per §11).
            $remaining = RentalApplication::query()
                ->where('workspace_id', $lease->workspace_id)
                ->where('property_unit_id', $lease->property_unit_id)
                ->open()
                ->get();

            foreach ($remaining as $other) {
                $this->applicationLifecycle->markNotSelected(
                    $other,
                    $actor,
                    'The application was not selected — the unit was leased to another applicant ('.$lease->lease_reference.').',
                );
            }

            $this->record($lease, $from, LeaseStatus::Active, $actor, 'Lease activated');

            // ── The R7 financial seam (deviation R6-D1's documented hook) ──
            // The deposit container (BR-74 liability) and the receivable
            // rows (BR-70: advance + one monthly rent per term month) come
            // to life INSIDE the same activation transaction — a lease that
            // never activates never carries a ledger, and a failed finance
            // walk rolls the activation back whole.
            $this->depositService->ensureForLease($lease);
            $this->scheduleGenerator->generateOnActivation($lease->refresh(), $actor);
        });
    }

    // ── Termination / cancellation / expiry ─────────────────────────────────

    /**
     * BR-58: early termination by the branch manager (or admin) with a
     * mandatory reason; frees the unit (rented → available). Deposit
     * settlement rides the R7 seam.
     *
     * @throws ValidationException empty reason
     */
    public function terminate(Lease $lease, User $manager, string $reason): void
    {
        $this->assertReason($reason);

        $lease->assertTransitionTo(LeaseStatus::Terminated);

        DB::transaction(function () use ($lease, $manager, $reason): void {
            $from = $lease->status;
            $lease->forceFill([
                'status' => LeaseStatus::Terminated,
                'terminated_at' => now(),
                'termination_reason' => $reason,
            ])->save();

            $this->record($lease, $from, LeaseStatus::Terminated, $manager, $reason);

            $this->releaseListing($lease, $manager, 'Lease '.$lease->lease_reference.' terminated early');
        });
    }

    /**
     * Cancel an unsigned lease (draft | awaiting_signatures |
     * partially_signed → cancelled). The application reservation releases
     * (the R6-exclusive not-selected sweep — which frees the listing back
     * to available through R4's release walk). The outstanding signature
     * placeholders are never voided by a cancellation: they stay pending,
     * refused by the sign gate on the lease's state.
     *
     * @throws ValidationException empty reason
     */
    public function cancel(Lease $lease, User $actor, string $reason): void
    {
        $this->assertReason($reason);

        $lease->assertTransitionTo(LeaseStatus::Cancelled);

        DB::transaction(function () use ($lease, $actor, $reason): void {
            $from = $lease->status;
            $lease->forceFill(['status' => LeaseStatus::Cancelled])->save();

            $this->record($lease, $from, LeaseStatus::Cancelled, $actor, $reason);

            // The deal is off: the application is rejected through R6's
            // exclusive not-selected writer (the transition map cannot
            // reach rejected from approved — the lease service sweeps it,
            // releasing the reservation it held). The outstanding
            // signature placeholders stay PENDING — the sign gate refuses
            // them on the cancelled lease's state, and the rows remain
            // the untampered record of what was issued.
            $application = $lease->application()->first();
            if ($application !== null && $application->isOpen()) {
                $this->applicationLifecycle->markNotSelected(
                    $application,
                    $actor,
                    'The application was not selected — lease '.$lease->lease_reference.' was cancelled: '.$reason,
                );
            }
        });
    }

    /**
     * active → expired (the scheduled end-of-term transition; the runner
     * is a later workstream job). Frees the unit.
     */
    public function expire(Lease $lease, ?User $actor = null): void
    {
        $lease->assertTransitionTo(LeaseStatus::Expired);

        DB::transaction(function () use ($lease, $actor): void {
            $from = $lease->status;
            $lease->forceFill(['status' => LeaseStatus::Expired])->save();

            $this->record($lease, $from, LeaseStatus::Expired, $actor, 'Lease reached its end date');

            $this->releaseListing($lease, $actor, 'Lease '.$lease->lease_reference.' expired');
        });
    }

    // ── Renewal reminders (BR-85) ───────────────────────────────────────────

    /**
     * The renewal-reminder window + dedupe stamp. DUE when the lease is
     * `active` and the as-of moment sits inside one of the configured
     * windows (BR-85: 60 and 30 days before end, defaults from settings)
     * and the reminder has not been sent yet (renewal_reminder_sent_at is
     * the dedupe key — ONE reminder per lease). The stamp carries the
     * scheduler's as-of moment; the actual notification send is the R8
     * communication workstream's job.
     */
    public function flagRenewalReminder(Lease $lease, Carbon $asOf): bool
    {
        if ($lease->status !== LeaseStatus::Active || $lease->renewal_reminder_sent_at !== null) {
            return false;
        }

        $settings = AppSetting::current();
        $days = [(int) $settings->renewal_reminder_days_first, (int) $settings->renewal_reminder_days_second];

        $daysToEnd = (int) $lease->end_date->copy()->startOfDay()->diffInDays($asOf->copy()->startOfDay(), false);

        // signed diff: negative when the end date is ahead of $asOf.
        $due = collect($days)->contains(fn (int $window): bool => abs($daysToEnd) <= $window && $daysToEnd < 0);

        if (! $due) {
            return false;
        }

        $lease->forceFill(['renewal_reminder_sent_at' => $asOf->copy()])->save();

        return true;
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * BR-50: the application must be APPROVED (the only reachable leasable
     * state — the submit gate refuses new applications while the offer is
     * reserved).
     */
    private function assertApplicationLeasable(RentalApplication $application): void
    {
        // Refresh first: the status column is lifecycle-owned (not mass-
        // assignable), so a row stamped directly carries its state only
        // after a re-read (the DB default fills it in).
        $application->refresh();

        if ($application->status !== ApplicationStatus::Approved) {
            throw new InvalidLeaseTransition(
                "A lease can only be drafted from an APPROVED application (this one is '{$application->status->value}').",
            );
        }

        $listing = $application->listing;

        if ($listing->availability_status === ListingAvailabilityStatus::Rented) {
            throw new InvalidLeaseTransition('The unit behind this application is already rented.');
        }
    }

    /** BR-50: the owner and client profiles must be active (AD-07 aware). */
    private function assertPartiesLeasable(RentalApplication $application): void
    {
        $owner = OwnerProfile::query()->withTrashed()->whereKey($application->listing->owner_profile_id)->first();
        $client = ClientProfile::query()->withTrashed()->whereKey($application->client_profile_id)->first();

        if ($owner === null || $owner->trashed() || $owner->status !== OwnerProfileStatus::Active) {
            throw new InvalidLeaseTransition('The owner profile is not active; the lease is blocked.');
        }

        if ($client === null || $client->trashed() || $client->status !== ClientProfileStatus::Active) {
            throw new InvalidLeaseTransition('The client profile is not active; the lease is blocked.');
        }
    }

    /** BR-53: the term bounds from settings (shared with R4's validation). */
    private function assertTermBounds(mixed $startDate, mixed $durationMonths): void
    {
        if (! is_string($startDate) || trim($startDate) === '') {
            throw ValidationException::withMessages([
                'start_date' => __('leases.lifecycle.start_date_required'),
            ]);
        }

        $settings = AppSetting::current();
        $minMonths = (int) $settings->min_lease_term_months;
        $maxMonths = (int) $settings->max_lease_term_months;

        if (! is_numeric($durationMonths) || (int) $durationMonths < $minMonths || (int) $durationMonths > $maxMonths) {
            throw ValidationException::withMessages([
                'duration_months' => __('leases.lifecycle.duration_out_of_bounds', ['min' => $minMonths, 'max' => $maxMonths]),
            ]);
        }
    }

    /**
     * BR-53: end_date = start_date + term_months − 1 day, month-aligned
     * WITHOUT overflow (Carbon's addMonthsNoOverflow clamps a January 31
     * start to February's last day).
     */
    public function computeEndDate(Carbon $start, int $months): Carbon
    {
        return $start->copy()->addMonthsNoOverflow($months)->subDay()->startOfDay();
    }

    /** Free the unit's offer (rented → available) — R6's exclusive write. */
    private function releaseListing(Lease $lease, ?User $actor, string $reason): void
    {
        $listing = $lease->listing();

        if ($listing === null || $listing->availability_status !== ListingAvailabilityStatus::Rented) {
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
                'reason' => __('leases.lifecycle.reason_required'),
            ]);
        }
    }

    /**
     * @throws AllocationFailed
     */
    private function allocateReference(Workspace|int $workspace, ?Branch $branch): AllocatedReference
    {
        $segments = (array) config('properties.reference.branch_segments', []);
        $segment = $branch !== null
            ? ($segments[$branch->slug]
                ?? mb_strtoupper(mb_substr($branch->slug, 0, (int) config('properties.reference.segment_fallback_length', 2))))
            : 'XX';

        return $this->allocator->allocate(
            $workspace,
            SequenceType::Lease,
            (string) config('leases.reference.lease_prefix', 'LSE-').$segment.'-',
        );
    }

    /**
     * One append-only history row per transition.
     */
    private function record(
        Lease $lease,
        ?LeaseStatus $from,
        LeaseStatus $to,
        ?User $actor,
        ?string $reason = null,
    ): void {
        LeaseStatusHistory::create([
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'old_status' => $from?->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actor?->id,
            'reason' => $reason,
        ]);
    }
}
