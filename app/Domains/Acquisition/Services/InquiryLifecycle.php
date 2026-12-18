<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Services;

use App\Domains\Acquisition\Enums\InquirySource;
use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Exceptions\InvalidInquiryTransition;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\InquiryStatusHistory;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Services\AllocatedReference;
use App\Domains\Property\Services\ReferenceAllocator;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * InquiryLifecycle — the intake state machine for client inquiries
 * (Phase R4, FINAL-INTEGRATED-SCHEMA §2.5.1–2.5.2). Every transition:
 *  1. is validated against the approved transition map (illegal moves fail
 *     loudly before anything mutates);
 *  2. writes one append-only inquiry_status_history row;
 *  3. happens through this service — controllers never mutate status.
 *
 * THE IDENTIFICATION INVARIANT: an inquiry is identifiable EITHER by a
 * linked client profile OR by contact name + (phone or email). The profile
 * link is set once (identify()) and never re-pointed — the anonymous
 * walk-in is the front desk's concern until it becomes a client.
 *
 * BRANCH ROUTING (the receptionist queue is branch-owned): explicit branch
 * → the referenced listing's branch → the client's registering branch →
 * the workspace's first active branch. Deterministic, tested, and
 * overridable by the caller.
 */
class InquiryLifecycle
{
    public function __construct(
        private readonly ReferenceAllocator $allocator,
    ) {}

    /**
     * Create (log) an inquiry. The branch resolution and the identification
     * invariant are checked before anything is written; the reference is
     * allocated inside the creation transaction (rollback-safe).
     *
     * @param  array<string, mixed>  $data  clientProfile|listing|property|branch|contactName|contactPhone|contactEmail|source|subject|message
     *
     * @throws ValidationException when nobody is identifiable
     * @throws Throwable on database failure
     */
    public function create(Workspace $workspace, array $data, ?User $actor): ClientInquiry
    {
        $source = InquirySource::from($data['source'] ?? InquirySource::Other->value);
        $clientProfile = $data['clientProfile'] ?? null;
        $listing = $data['listing'] ?? null;
        $contactName = $data['contactName'] ?? null;
        $contactPhone = $data['contactPhone'] ?? null;
        $contactEmail = $data['contactEmail'] ?? null;

        $this->assertIdentifiable($clientProfile, $contactName, $contactPhone, $contactEmail);

        $branch = $this->resolveBranch($workspace, $data['branch'] ?? null, $listing, $clientProfile);

        return DB::transaction(function () use ($workspace, $data, $source, $clientProfile, $listing, $contactName, $contactPhone, $contactEmail, $branch, $actor): ClientInquiry {
            $reference = $this->allocateReference($workspace, $branch);

            $inquiry = ClientInquiry::query()->create([
                'workspace_id' => $workspace->id,
                'branch_id' => $branch->id,
                'listing_id' => $listing?->id,
                'property_id' => ($data['property'] ?? null) instanceof Property ? $data['property']->id : $listing?->property_id,
                'inquiry_reference' => $reference->reference,
                'contact_name' => $contactName,
                'contact_phone' => $contactPhone,
                'contact_email' => $contactEmail,
                'source' => $source->value,
                'subject' => $data['subject'] ?? null,
                'message' => $data['message'] ?? null,
                'assigned_to_user_id' => ($data['assignedTo'] ?? null)?->id,
                'created_by_user_id' => $actor !== null ? $actor->id : ($data['assignedTo'] ?? null)?->id,
            ])->refresh();

            // The identification link is lifecycle-owned (not mass-assignable).
            if ($clientProfile !== null) {
                $inquiry->forceFill(['client_profile_id' => $clientProfile->id])->save();
            }

            $this->record($inquiry, null, InquiryStatus::New, $actor);

            return $inquiry;
        });
    }

    /**
     * Link a client profile to an anonymous inquiry — exactly once
     * ("set once identified" per §2.5.1).
     *
     * @throws InvalidInquiryTransition when the link is already set
     */
    public function identify(ClientInquiry $inquiry, ClientProfile $clientProfile, ?User $actor): void
    {
        if ($inquiry->client_profile_id !== null) {
            throw new InvalidInquiryTransition(
                "Inquiry {$inquiry->inquiry_reference} is already identified; the profile link never re-points.",
            );
        }

        $inquiry->forceFill(['client_profile_id' => $clientProfile->id])->save();
    }

    /**
     * new → assigned (with the handler stamped as a current assignment).
     */
    public function assign(ClientInquiry $inquiry, User $staff, ?User $actor = null): void
    {
        $inquiry->assertTransitionTo(InquiryStatus::Assigned);

        $from = $inquiry->status;
        $inquiry->forceFill(['status' => InquiryStatus::Assigned, 'assigned_to_user_id' => $staff->id])->save();
        $this->record($inquiry, $from, InquiryStatus::Assigned, $actor);
    }

    /**
     * assigned → in_progress (or new → in_progress for a directly-worked lead).
     */
    public function beginProgress(ClientInquiry $inquiry, ?User $actor = null): void
    {
        $inquiry->assertTransitionTo(InquiryStatus::InProgress);

        $from = $inquiry->status;
        $inquiry->forceFill(['status' => InquiryStatus::InProgress])->save();
        $this->record($inquiry, $from, InquiryStatus::InProgress, $actor);
    }

    /**
     * → converted: the inquiry produced an application or a viewing.
     * Called BY the owning services (ApplicationLifecycle / ViewingLifecycle
     * receive the inquiry) — terminal.
     */
    public function convert(ClientInquiry $inquiry, ?User $actor = null, ?string $reason = null): void
    {
        $inquiry->assertTransitionTo(InquiryStatus::Converted);

        $from = $inquiry->status;
        $inquiry->forceFill(['status' => InquiryStatus::Converted])->save();
        $this->record($inquiry, $from, InquiryStatus::Converted, $actor, $reason);
    }

    /**
     * → closed: the lead is lost, unreachable or withdrawn. Reason mandatory.
     *
     * @throws ValidationException empty reason
     */
    public function close(ClientInquiry $inquiry, ?User $actor, string $reason): void
    {
        $this->assertReason($reason);

        $inquiry->assertTransitionTo(InquiryStatus::Closed);

        $from = $inquiry->status;
        $inquiry->forceFill(['status' => InquiryStatus::Closed])->save();
        $this->record($inquiry, $from, InquiryStatus::Closed, $actor, $reason);
    }

    /**
     * The reference allocation (`INQ-<segment>-00001`): `INQ-` + the
     * branch's short segment + the zero-padded workspace_sequence value.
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
            SequenceType::Inquiry,
            (string) config('acquisition.reference.inquiry_prefix', 'INQ-').$segment.'-',
        );
    }

    // ── Gates (internals) ───────────────────────────────────────────────────

    /**
     * The identification invariant: profile XOR (name + a contact channel).
     */
    private function assertIdentifiable(
        ?ClientProfile $clientProfile,
        ?string $contactName,
        ?string $contactPhone,
        ?string $contactEmail,
    ): void {
        if ($clientProfile !== null) {
            return;
        }

        $named = trim((string) $contactName) !== '';
        $reachable = trim((string) $contactPhone) !== '' || trim((string) $contactEmail) !== '';

        if (! $named || ! $reachable) {
            throw ValidationException::withMessages([
                'contact_name' => __('acquisition.lifecycle.unidentifiable'),
            ]);
        }
    }

    /**
     * Deterministic branch routing: explicit → listing → client profile →
     * the workspace's first active branch.
     */
    private function resolveBranch(Workspace $workspace, ?Branch $explicit, ?PropertyListing $listing, ?ClientProfile $clientProfile): Branch
    {
        if ($explicit instanceof Branch) {
            return $explicit;
        }

        if ($listing !== null) {
            $fromListing = Branch::query()->whereKey($listing->branch_id)->first();
            if ($fromListing !== null) {
                return $fromListing;
            }
        }

        if ($clientProfile !== null && $clientProfile->branch_id !== null) {
            $fromProfile = Branch::query()->whereKey($clientProfile->branch_id)->first();
            if ($fromProfile !== null) {
                return $fromProfile;
            }
        }

        $fallback = Branch::query()
            ->where('workspace_id', $workspace->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if ($fallback === null) {
            throw ValidationException::withMessages([
                'branch_id' => __('acquisition.lifecycle.branch_required'),
            ]);
        }

        return $fallback;
    }

    /**
     * @throws ValidationException empty reason
     */
    private function assertReason(string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('acquisition.lifecycle.reason_required'),
            ]);
        }
    }

    /**
     * One append-only history row per transition.
     */
    private function record(
        ClientInquiry $inquiry,
        ?InquiryStatus $from,
        InquiryStatus $to,
        ?User $actor,
        ?string $reason = null,
    ): void {
        InquiryStatusHistory::create([
            'workspace_id' => $inquiry->workspace_id,
            'inquiry_id' => $inquiry->id,
            'old_status' => $from?->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actor?->id,
            'reason' => $reason,
        ]);
    }
}
