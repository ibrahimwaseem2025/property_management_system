<?php

declare(strict_types=1);

namespace App\Domains\Property\Services;

use App\Domains\Branches\Models\Branch;
use App\Domains\Profiles\Enums\OwnerProfileStatus;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\PropertyOperationalStatus;
use App\Domains\Property\Enums\RegistrationStatus;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Enums\UnitFurnishedStatus;
use App\Domains\Property\Enums\UnitOperationalStatus;
use App\Domains\Property\Exceptions\InvalidRegistrationTransition;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Models\PropertyRegistrationHistory;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PropertyLifecycle — the ST-01 state machine for property registrations
 * (Phase R2, approved final model). Every transition:
 *  1. is validated against the ST-01 transition map (illegal moves fail
 *     LOUDLY before anything mutates);
 *  2. writes one append-only property_registration_history row;
 *  3. happens through this service — controllers never mutate status.
 *
 * BR-14: submission (and resubmission) requires the owner profile to be
 * `active`, phone-verified and not soft-deleted.
 *
 * Approval is the single conversion point into the rentable world: inside
 * ONE transaction it creates the property (code allocated from
 * workspace_sequences), the first unit (attributes from the form), the
 * initial 100 % ownership row (valid_from = approval date), stamps
 * approved_property_id (UNIQUE — one conversion per registration) and
 * closes the history. Any failure rolls the whole walk back.
 */
class PropertyLifecycle
{
    /** The unit code of the single/first unit created from a registration. */
    private const FIRST_UNIT_CODE = 'A-1';

    public function __construct(
        private readonly ReferenceAllocator $allocator,
        private readonly BranchResolver $branchResolver,
    ) {}

    // ── Owner-side transitions ──────────────────────────────────────────────

    /**
     * Owner submits (draft → submitted) or resubmits
     * (changes_requested → submitted). BR-14 is re-checked on every round;
     * the serving branch is DERIVED from the seeded coverage (BR-20) and
     * stays staff-adjustable — ambiguity is left to staff, never guessed.
     *
     * @throws InvalidRegistrationTransition illegal move or BR-14 failure
     */
    public function submit(PropertyRegistration $registration, User $actor): void
    {
        $this->assertOwnerSubmissionEligible($registration);
        $registration->assertTransitionTo(RegistrationStatus::Submitted);

        DB::transaction(function () use ($registration, $actor): void {
            $from = $registration->status;

            $registration->forceFill([
                'status' => RegistrationStatus::Submitted,
                'submitted_at' => now(),
                'reviewed_by_user_id' => null,
                'reviewed_at' => null,
                'rejection_reason' => null,
            ])->save();

            // BR-20: derive the serving branch from the coverage mapping.
            // One covering branch is deterministic; several or none is a
            // staff decision, not a guess.
            if ($registration->branch_id === null) {
                $this->applyDerivedBranch($registration);
            }

            $this->record($registration, $from, RegistrationStatus::Submitted, $actor);
        });
    }

    /**
     * Owner withdraws (from any pre-terminal state → withdrawn).
     *
     * @throws InvalidRegistrationTransition
     */
    public function withdraw(PropertyRegistration $registration, User $actor): void
    {
        $registration->assertTransitionTo(RegistrationStatus::Withdrawn);

        DB::transaction(function () use ($registration, $actor): void {
            $from = $registration->status;

            $registration->forceFill(['status' => RegistrationStatus::Withdrawn])->save();

            $this->record($registration, $from, RegistrationStatus::Withdrawn, $actor);
        });
    }

    // ── Staff-side transitions ──────────────────────────────────────────────

    /**
     * Specialist takes the submission (submitted → under_review).
     *
     * @throws InvalidRegistrationTransition
     */
    public function review(PropertyRegistration $registration, User $actor): void
    {
        $registration->assertTransitionTo(RegistrationStatus::UnderReview);

        DB::transaction(function () use ($registration, $actor): void {
            $from = $registration->status;

            $registration->forceFill([
                'status' => RegistrationStatus::UnderReview,
                'assigned_to_user_id' => $actor->id,
            ])->save();

            $this->record($registration, $from, RegistrationStatus::UnderReview, $actor);
        });
    }

    /**
     * Approve (under_review → approved) — THE conversion transaction.
     *
     * @return Property the created approved property
     *
     * @throws InvalidRegistrationTransition illegal move
     * @throws ValidationException no serving branch can be established
     * @throws Throwable any database failure (everything rolls back)
     */
    public function approve(PropertyRegistration $registration, User $actor): Property
    {
        $registration->assertTransitionTo(RegistrationStatus::Approved);

        return DB::transaction(function () use ($registration, $actor): Property {
            $branch = $this->establishBranch($registration);

            // One race-free reference per workspace (H4R-ML-00012 style).
            $allocated = $this->allocator->allocate(
                $registration->workspace_id,
                SequenceType::Property,
                $this->propertyPrefix($branch),
            );

            $from = $registration->status;

            $property = Property::create([
                'workspace_id' => $registration->workspace_id,
                'property_code' => $allocated->reference,
                'property_type_id' => $registration->property_type_id,
                'name' => $registration->proposed_name ?? ('Property '.$allocated->reference),
                'description' => null,
                'island_id' => $registration->island_id,
                'local_area_id' => $registration->local_area_id,
                'house_name' => $registration->house_name,
                'plot_name' => $registration->plot_name,
                'goalhi' => $registration->goalhi,
                'address_line' => $registration->address_details,
                'operational_status' => PropertyOperationalStatus::Active,
                'branch_id' => $branch->id,
                'created_by_user_id' => $actor->id,
            ]);

            // The first unit carries the registered attributes.
            PropertyUnit::create([
                'workspace_id' => $registration->workspace_id,
                'property_id' => $property->id,
                'unit_code' => self::FIRST_UNIT_CODE,
                'bedrooms' => $registration->room_count,
                'bathrooms' => $registration->bathroom_count,
                'furnished_status' => $registration->furnished_status,
                'operational_status' => UnitOperationalStatus::Active,
            ]);

            // Initial ownership: the submitter at 100 %, dated from approval.
            PropertyOwnership::create([
                'workspace_id' => $registration->workspace_id,
                'property_id' => $property->id,
                'owner_profile_id' => $registration->owner_profile_id,
                'ownership_percentage' => '100',
                'valid_from' => now()->toDateString(),
                'verification_status' => 'unverified',
                'recorded_by_user_id' => $actor->id,
            ]);

            $registration->forceFill([
                'status' => RegistrationStatus::Approved,
                'approved_property_id' => $property->id,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ])->save();

            $this->record($registration, $from, RegistrationStatus::Approved, $actor);

            return $property;
        });
    }

    /**
     * Reject (under_review → rejected). A reason is MANDATORY — it is the
     * owner-facing explanation and the audit trail.
     *
     * @throws InvalidRegistrationTransition
     * @throws ValidationException empty reason
     */
    public function reject(PropertyRegistration $registration, User $actor, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('properties.registration.rejection_reason_required'),
            ]);
        }

        $registration->assertTransitionTo(RegistrationStatus::Rejected);

        DB::transaction(function () use ($registration, $actor, $reason): void {
            $from = $registration->status;

            $registration->forceFill([
                'status' => RegistrationStatus::Rejected,
                'rejection_reason' => $reason,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ])->save();

            $this->record($registration, $from, RegistrationStatus::Rejected, $actor, $reason);
        });
    }

    /**
     * Request changes (under_review → changes_requested) — the revision
     * loop back to the owner.
     *
     * @throws InvalidRegistrationTransition
     */
    public function requestChanges(PropertyRegistration $registration, User $actor, string $remarks): void
    {
        $registration->assertTransitionTo(RegistrationStatus::ChangesRequested);

        DB::transaction(function () use ($registration, $actor, $remarks): void {
            $from = $registration->status;

            $registration->forceFill([
                'status' => RegistrationStatus::ChangesRequested,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ])->save();

            $this->record($registration, $from, RegistrationStatus::ChangesRequested, $actor, $remarks);
        });
    }

    // ── Gates ───────────────────────────────────────────────────────────────

    /**
     * BR-14 + AD-07: the owner profile must exist, be active, phone-verified
     * and not soft-deleted before anything can be submitted.
     *
     * @throws InvalidRegistrationTransition
     */
    public function assertOwnerSubmissionEligible(PropertyRegistration $registration): void
    {
        $profile = OwnerProfile::query()
            ->withTrashed()
            ->whereKey($registration->owner_profile_id)
            ->first();

        if ($profile === null || $profile->trashed()) {
            throw new InvalidRegistrationTransition(
                'The owner profile behind this registration no longer exists (AD-07); submission is blocked.',
            );
        }

        if ($profile->status !== OwnerProfileStatus::Active) {
            throw new InvalidRegistrationTransition(
                "BR-14: the owner profile must be verified and active to submit (currently '{$profile->status->value}').",
            );
        }

        if ($profile->phone_verified_at === null) {
            throw new InvalidRegistrationTransition(
                'BR-14: the owner profile has no verified phone number; submission is blocked.',
            );
        }
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Derive and stamp the serving branch at submission when the coverage
     * mapping is unambiguous (BR-20). Ambiguity/absence is staff business.
     */
    private function applyDerivedBranch(PropertyRegistration $registration): void
    {
        try {
            $branch = $this->branchResolver->resolve($registration->workspace_id, $registration->island_id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return; // staff adjusts (BR-20's staff-adjustable clause)
        }

        $registration->forceFill(['branch_id' => $branch->id])->save();
    }

    /**
     * Establish the serving branch for approval: the staff-adjusted branch
     * recorded on the registration, or a deterministic derivation. A
     * property cannot exist without one (branch_id NOT NULL, BR-20).
     *
     * @throws ValidationException when no branch can be established
     */
    private function establishBranch(PropertyRegistration $registration): Branch
    {
        if ($registration->branch_id !== null) {
            $recorded = Branch::query()
                ->withoutGlobalScope('workspace')
                ->whereKey($registration->branch_id)
                ->first();

            if ($recorded !== null && $recorded->is_active) {
                return $recorded;
            }
        }

        try {
            return $this->branchResolver->resolve($registration->workspace_id, $registration->island_id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            throw ValidationException::withMessages([
                'branch_id' => __('properties.registration.branch_required'),
            ]);
        }
    }

    /**
     * The workspace-scoped property-code prefix: `H4R-ML-00012` style —
     * `H4R-` + the branch's short segment + `-`. Segments are configuration
     * (config/properties.php), with a deterministic fallback for unlisted
     * branches.
     */
    private function propertyPrefix(Branch $branch): string
    {
        $segments = (array) config('properties.reference.branch_segments', []);
        $segment = $segments[$branch->slug]
            ?? mb_strtoupper(mb_substr($branch->slug, 0, (int) config('properties.reference.segment_fallback_length', 2)));

        return config('properties.reference.property_prefix', 'H4R-').$segment.'-';
    }

    /**
     * One append-only history row per transition.
     */
    private function record(
        PropertyRegistration $registration,
        RegistrationStatus $from,
        RegistrationStatus $to,
        ?User $actor,
        ?string $remarks = null,
    ): void {
        PropertyRegistrationHistory::create([
            'workspace_id' => $registration->workspace_id,
            'registration_id' => $registration->id,
            'old_status' => $from->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actor?->id,
            'remarks' => $remarks,
        ]);
    }
}
