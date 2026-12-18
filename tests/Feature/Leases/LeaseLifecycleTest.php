<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Exceptions\InvalidLeaseTransition;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseStatusHistory;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Leases\Services\SignatureService;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase R6 — the lease lifecycle (FINAL-INTEGRATED-SCHEMA §2.7.1–2.7.2,
 * ST-05, BR-50/51/52/53/56/57/58/59).
 *
 * Vocabulary mapping (§11): the blueprint's `pending_approval` state is
 * carried by the draft row's approved_by/at columns (BR-52) — approval and
 * send-for-signatures are two steps, the second gated on the first.
 *
 * R6-owned activation writes: lease `active` + activated_at + the unit's
 * listing `rented` (with history) + the application `converted_to_lease` +
 * the remaining open applications on the unit `rejected` (BR-35, the
 * not_selected vocabulary). The security-deposit row and the advance/first
 * rent schedules are R7's financial ledger (tables owned by R7) — the
 * activation transaction is the documented seam (deviation R6-D1).
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->staff = User::factory()->create();
    $this->manager = User::factory()->create();
    // Deterministic contract bytes for the document tests (bound BEFORE
    // the lifecycle resolves its generator).
    app()->bind(ContractPdfEngine::class, fn () => new class implements ContractPdfEngine
    {
        public function render(string $html, string $title): string
        {
            return 'PDF-BYTES::'.sha1($html).'::'.strlen($html);
        }
    });

    $this->lifecycle = app(LeaseLifecycle::class);

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($unit)->published()->createOne(['monthly_rent' => '15000.00']);
    $this->ownerProfile = $this->listing->ownerProfile;
    $this->client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    // A ready application: submitted → reviewed → approved (listing reserved).
    $this->application = app(ApplicationLifecycle::class)->submit($this->listing, $this->client, [
        'source' => 'client_portal',
        'requestedStartDate' => now()->addDays(7)->toDateString(),
        'requestedDurationMonths' => 12,
    ]);
    app(ApplicationLifecycle::class)->beginReview($this->application, $this->staff);
    app(ApplicationLifecycle::class)->approve($this->application, $this->staff);
});

function leaseTerms(): array
{
    return [
        'startDate' => now()->addDays(7)->toDateString(),
        'durationMonths' => 12,
        'monthlyRent' => '15000.00',
        'advanceAmount' => '15000.00',
        'securityDepositAmount' => '15000.00',
        'paymentFrequency' => 'monthly',
    ];
}

function signedActiveLease(): array
{
    // Shared walk: draft → approved → awaiting_signatures → both signed.
    // Uses the binding-fake PDF engine (deterministic bytes).
    test()->lifecycle->approve(test()->draftedLease, test()->manager);
    test()->lifecycle->sendForSignatures(test()->draftedLease, test()->staff);

    $documents = test()->draftedLease->documents()->orderByDesc('document_version')->get();
    $signatureService = app(SignatureService::class);

    $ownerSignature = $documents->first()->signatures()->where('signer_role', 'owner')->sole();
    $clientSignature = $documents->first()->signatures()->where('signer_role', 'client')->sole();

    $signatureService->sign($ownerSignature, $ownerSignature->signer, [
        'method' => 'typed_name',
        'typedName' => $ownerSignature->signer->fullName(),
    ]);
    $signatureService->sign($clientSignature, $clientSignature->signer, [
        'method' => 'typed_name',
        'typedName' => $clientSignature->signer->fullName(),
    ]);

    return [$ownerSignature, $clientSignature];
}

beforeEach(function () {
    $this->draftedLease = $this->lifecycle->draftFromApplication($this->application, $this->staff, leaseTerms());
});

// ── BR-50: lease creation gates ─────────────────────────────────────────────

it('drafts a lease from an approved application with computed terms', function () {
    expect($this->draftedLease->status)->toBe(LeaseStatus::Draft)
        ->and($this->draftedLease->lease_reference)->toMatch('/^LSE-ML-\d{5}$/')
        ->and($this->draftedLease->application_id)->toBe($this->application->id)
        ->and($this->draftedLease->property_unit_id)->toBe($this->listing->property_unit_id)
        ->and($this->draftedLease->owner_profile_id)->toBe($this->ownerProfile->id)
        ->and($this->draftedLease->client_profile_id)->toBe($this->client->id)
        ->and($this->draftedLease->executing_staff_user_id)->toBe($this->staff->id)
        ->and($this->draftedLease->duration_months)->toBe(12)
        ->and((float) $this->draftedLease->monthly_rent)->toBe(15000.0)
        ->and((float) $this->draftedLease->advance_amount)->toBe(15000.0)
        ->and((float) $this->draftedLease->security_deposit_amount)->toBe(15000.0)
        ->and($this->draftedLease->currency_code)->toBe('MVR')
        ->and($this->draftedLease->payment_frequency)->toBe('monthly')
        ->and(LeaseStatusHistory::query()->where('lease_id', $this->draftedLease->id)->count())->toBe(1);
});

it('computes end_date = start_date + term_months − 1 day (table, incl. leap year)', function () {
    $table = [
        ['2026-01-01', 12, '2026-12-31'],
        ['2026-06-15', 1, '2026-07-14'],
        ['2026-03-01', 36, '2029-02-28'],
        // January 31 start: February is the clamp (2024 is a leap year).
        ['2024-01-31', 1, '2024-02-28'],
        // The same start in a NON-leap year clamps a day earlier.
        ['2023-01-31', 1, '2023-02-27'],
        // A leap-day start rolls the anniversary to the month clamp.
        ['2024-02-29', 12, '2025-02-27'],
        ['2024-02-29', 1, '2024-03-28'],
    ];

    foreach ($table as [$start, $months, $expected]) {
        // A fresh client per row — BR-33 holds one OPEN application per
        // (client, unit), and every row here is an open approved one.
        $application = RentalApplication::query()->make([])->forceFill([
            'workspace_id' => $this->workspace->id,
            'application_reference' => 'APP-T-'.str_pad((string) $months.$start, 5, '0', STR_PAD_LEFT),
            'listing_id' => $this->listing->id,
            'property_unit_id' => $this->listing->property_unit_id,
            'client_profile_id' => ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()])->id,
            'branch_id' => $this->branch->id,
            'source' => 'client_portal',
            'requested_start_date' => $start,
            'requested_duration_months' => $months,
            'currency_code' => 'MVR',
            'status' => 'approved',
            'submitted_at' => now(),
        ]);
        $application->save();

        $lease = $this->lifecycle->draftFromApplication($application, $this->staff, [
            'startDate' => $start,
            'durationMonths' => $months,
            'monthlyRent' => '15000.00',
        ]);

        expect($lease->end_date->toDateString())->toBe($expected, "start {$start} + {$months}m")
            // duration_months and the dates stay consistent (service-computed).
            ->and($lease->start_date->toDateString())->toBe($start);
    }
});

it('refuses drafting from an application that is not approved (BR-50)', function () {
    // The listing is reserved (the approved application holds it), so a
    // fresh portal submit is gate-refused — stamp a pending application
    // directly to reach the only reachable non-approved state.
    $pending = RentalApplication::query()->make([])->forceFill([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-PE-00001',
        'listing_id' => $this->listing->id,
        'property_unit_id' => $this->listing->property_unit_id,
        'client_profile_id' => ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()])->id,
        'branch_id' => $this->branch->id,
        'source' => 'staff_match',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);
    $pending->save();

    expect(fn () => $this->lifecycle->draftFromApplication($pending, $this->staff, leaseTerms()))
        ->toThrow(InvalidLeaseTransition::class)
        ->and($pending->refresh()->status)->toBe(ApplicationStatus::Submitted);
});

it('refuses drafting when the owner or client profile is not active', function () {
    $this->client->forceFill(['status' => 'blocked'])->save();

    expect(fn () => $this->lifecycle->draftFromApplication($this->application, $this->staff, leaseTerms()))
        ->toThrow(InvalidLeaseTransition::class);

    $this->client->forceFill(['status' => 'active'])->save();
    $this->ownerProfile->forceFill(['status' => 'suspended'])->save();

    expect(fn () => $this->lifecycle->draftFromApplication($this->application, $this->staff, leaseTerms()))
        ->toThrow(InvalidLeaseTransition::class);
});

it('validates the term bounds from settings (BR-53)', function () {
    foreach ([0, 121] as $months) {
        expect(fn () => $this->lifecycle->draftFromApplication($this->application, $this->staff, array_merge(leaseTerms(), [
            'durationMonths' => $months,
        ])))->toThrow(ValidationException::class);
    }
});

it('keeps executing staff and creation date immutable (BR-51)', function () {
    expect(fn () => $this->draftedLease->forceFill(['executing_staff_user_id' => $this->manager->id])->save())
        ->toThrow(RuntimeException::class);

    // created_by evidence survives: the reference + executing staff are the
    // same after any re-read.
    expect($this->draftedLease->refresh()->executing_staff_user_id)->toBe($this->staff->id);
});

// ── BR-52: the manager approval gate ────────────────────────────────────────

it('requires manager approval before signatures (BR-52)', function () {
    expect(fn () => $this->lifecycle->sendForSignatures($this->draftedLease, $this->staff))
        ->toThrow(InvalidLeaseTransition::class)
        ->and($this->draftedLease->refresh()->status)->toBe(LeaseStatus::Draft);
});

it('stamps approved_by/at on approval and refuses a self-approval', function () {
    // Four-eyes: the approver may not be the executing staff (UD-06).
    expect(fn () => $this->lifecycle->approve($this->draftedLease, $this->staff))
        ->toThrow(InvalidLeaseTransition::class)
        ->and($this->draftedLease->refresh()->approved_by_user_id)->toBeNull();

    $this->lifecycle->approve($this->draftedLease, $this->manager);

    expect($this->draftedLease->refresh()->approved_by_user_id)->toBe($this->manager->id)
        ->and($this->draftedLease->approved_at)->not->toBeNull()
        // Vocabulary mapping: pending_approval = approved_by set, status draft.
        ->and($this->draftedLease->status)->toBe(LeaseStatus::Draft);
});

it('refuses re-approval and approval of a non-draft lease', function () {
    $this->lifecycle->approve($this->draftedLease, $this->manager);
    $this->lifecycle->sendForSignatures($this->draftedLease, $this->staff);

    expect(fn () => $this->lifecycle->approve($this->draftedLease->refresh(), $this->manager))
        ->toThrow(InvalidLeaseTransition::class);
});

// ── The signature walk ──────────────────────────────────────────────────────

it('walks draft → awaiting_signatures → partially_signed with placeholders', function () {
    [$ownerSignature] = signedActiveLease();

    $lease = $this->draftedLease->refresh();

    // One signature in: partially_signed; fully_signed_at after both.
    expect($lease->status)->toBe(LeaseStatus::PartiallySigned)
        ->and($lease->fully_signed_at)->not->toBeNull()
        ->and($lease->documents)->toHaveCount(1)
        ->and($lease->documents->first()->document_version)->toBe(1)
        ->and($lease->signatures()->count())->toBe(2);
});

it('activates only after both signatures on the same final version (BR-56)', function () {
    // One signature only → activation refused.
    $this->lifecycle->approve($this->draftedLease, $this->manager);
    $this->lifecycle->sendForSignatures($this->draftedLease, $this->staff);

    $document = $this->draftedLease->documents()->sole();
    $signatureService = app(SignatureService::class);
    $ownerSignature = $document->signatures()->where('signer_role', 'owner')->sole();
    $signatureService->sign($ownerSignature, $ownerSignature->signer, [
        'method' => 'typed_name',
        'typedName' => $ownerSignature->signer->fullName(),
    ]);

    expect(fn () => $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff))
        ->toThrow(InvalidLeaseTransition::class);

    // The second signature completes the walk → activation succeeds.
    $clientSignature = $document->signatures()->where('signer_role', 'client')->sole();
    $signatureService->sign($clientSignature, $clientSignature->signer, [
        'method' => 'typed_name',
        'typedName' => $clientSignature->signer->fullName(),
    ]);

    $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff);

    expect($this->draftedLease->refresh()->status)->toBe(LeaseStatus::Active)
        ->and($this->draftedLease->activated_at)->not->toBeNull();
});

// ── The activation transaction (BR-57, R6-owned writes) ─────────────────────

it('activates atomically: lease, listing rented, applications converted/rejected', function () {
    // A rival open application on the SAME unit (stamped directly — the
    // listing is reserved so the submit gate blocks new portal entries).
    $rivalClient = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    $rival = RentalApplication::query()->make([])->forceFill([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-RV-00001',
        'listing_id' => $this->listing->id,
        'property_unit_id' => $this->listing->property_unit_id,
        'client_profile_id' => $rivalClient->id,
        'branch_id' => $this->branch->id,
        'source' => 'staff_match',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);
    $rival->save();

    signedActiveLease();
    $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff);

    $lease = $this->draftedLease->refresh();
    expect($lease->status)->toBe(LeaseStatus::Active)
        ->and($lease->activated_at)->not->toBeNull()
        // The listing flipped to rented with an availability history row.
        ->and($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Rented)
        ->and(ListingStatusHistory::query()->where('listing_id', $this->listing->id)->where('new_status', 'rented')->exists())->toBeTrue()
        // The lease's own application is converted (R6's exclusive writer).
        ->and($this->application->refresh()->status)->toBe(ApplicationStatus::ConvertedToLease)
        // BR-35: the rival becomes rejected with the not_selected reason.
        ->and($rival->refresh()->status)->toBe(ApplicationStatus::Rejected)
        ->and($rival->decision_reason)->toContain('not selected');
});

it('rolls back the whole activation when any step fails (atomicity)', function () {
    signedActiveLease();

    // Sabotage the availability write: a listener that throws once.
    $boom = new class
    {
        public bool $armed = true;
    };
    ListingStatusHistory::creating(function () use ($boom): void {
        if ($boom->armed) {
            $boom->armed = false;
            throw new RuntimeException('simulated ledger failure');
        }
    });

    expect(fn () => $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff))
        ->toThrow(RuntimeException::class);

    // NOTHING persisted: lease still awaiting, application still approved,
    // listing still reserved, no history rows.
    expect($this->draftedLease->refresh()->status)->toBe(LeaseStatus::PartiallySigned)
        ->and($this->draftedLease->activated_at)->toBeNull()
        ->and($this->application->refresh()->status)->toBe(ApplicationStatus::Approved)
        ->and($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Reserved)
        ->and(ListingStatusHistory::query()->where('new_status', 'rented')->exists())->toBeFalse();
});

it('refuses a second activation (single activation under repeat calls)', function () {
    signedActiveLease();
    $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff);

    expect(fn () => $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff))
        ->toThrow(InvalidLeaseTransition::class)
        ->and(Lease::query()->withoutGlobalScope('workspace')->where('status', 'active')->count())->toBe(1)
        ->and(ListingStatusHistory::query()->where('new_status', 'rented')->count())->toBe(1);
});

// ── Termination / cancellation (BR-58) ──────────────────────────────────────

it('terminates an active lease with manager authority and frees the unit', function () {
    signedActiveLease();
    $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff);

    expect(fn () => $this->lifecycle->terminate($this->draftedLease, $this->staff, '   '))
        ->toThrow(ValidationException::class);

    $this->lifecycle->terminate($this->draftedLease, $this->manager, 'Mutual agreement — tenant relocating abroad');

    expect($this->draftedLease->refresh()->status)->toBe(LeaseStatus::Terminated)
        ->and($this->draftedLease->terminated_at)->not->toBeNull()
        ->and($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available)
        ->and(ListingStatusHistory::query()->where('listing_id', $this->listing->id)->where('new_status', 'available')->exists())->toBeTrue();
});

it('cancels an unsigned lease and releases the application reservation', function () {
    $this->lifecycle->approve($this->draftedLease, $this->manager);
    $this->lifecycle->sendForSignatures($this->draftedLease, $this->staff);
    expect($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Reserved);

    $this->lifecycle->cancel($this->draftedLease, $this->manager, 'Tenant withdrew before signing');

    expect($this->draftedLease->refresh()->status)->toBe(LeaseStatus::Cancelled)
        ->and($this->application->refresh()->status)->toBe(ApplicationStatus::Rejected)
        ->and($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available);
});

// ── Renewal successor + reminder dedupe (BR-59/85) ──────────────────────────

it('drafts a renewal successor chained to its predecessor (BR-59)', function () {
    signedActiveLease();
    $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff);
    $predecessor = $this->draftedLease->refresh();

    $renewal = $this->lifecycle->draftRenewal($predecessor, $this->staff, array_merge(leaseTerms(), [
        'startDate' => $predecessor->end_date->addDay()->toDateString(),
    ]));

    expect($renewal->status)->toBe(LeaseStatus::Draft)
        ->and($renewal->renewed_from_lease_id)->toBe($predecessor->id)
        ->and($renewal->application_id)->toBeNull()
        // The predecessor is never edited by the renewal (BR-59): still
        // active, still holding its own end date.
        ->and($predecessor->refresh()->status)->toBe(LeaseStatus::Active)
        ->and($predecessor->terminated_at)->toBeNull();
});

it('dedupes the renewal reminder stamp (BR-85)', function () {
    signedActiveLease();
    $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff);
    $lease = $this->draftedLease->refresh();

    // Far from the end date: not due.
    expect($this->lifecycle->flagRenewalReminder($lease, $lease->start_date->copy()->addDays(10)))->toBeFalse()
        ->and($lease->refresh()->renewal_reminder_sent_at)->toBeNull();

    // Inside the 60-day window: due once.
    $dueDate = $lease->end_date->copy()->subDays(45);
    expect($this->lifecycle->flagRenewalReminder($lease, $dueDate))->toBeTrue()
        ->and($lease->refresh()->renewal_reminder_sent_at)->not->toBeNull();

    // Sent once — never again (single reminder, deduped by the stamp).
    expect($this->lifecycle->flagRenewalReminder($lease, $lease->end_date->copy()->subDays(10)))->toBeFalse()
        ->and($lease->refresh()->renewal_reminder_sent_at->equalTo($dueDate))->toBeTrue();
});

// ── Timezone storage ────────────────────────────────────────────────────────

it('stores lifecycle timestamps in UTC', function () {
    Carbon::setTestNow(Carbon::create(2026, 6, 15, 4, 30, 0, 'UTC'));

    try {
        signedActiveLease();
        $this->lifecycle->activate($this->draftedLease->refresh(), $this->staff);

        $raw = DB::table('leases')->where('id', $this->draftedLease->id)->first();
        expect($raw->activated_at)->toBe('2026-06-15 04:30:00');
    } finally {
        Carbon::setTestNow();
    }
});

// ── Workspace safety ────────────────────────────────────────────────────────

it('is workspace-scoped with anchored children', function () {
    // A second lease lives in ANOTHER workspace (the factory chain builds
    // its own listing/workspace stack): with a workspace context active
    // the global scope hides it, without the scope it is visible.
    Lease::factory()->createOne();
    $other = Workspace::factory()->create();

    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect(Lease::query()->get())->toHaveCount(1);
    } finally {
        app(WorkspaceContext::class)->set(null);
    }

    expect(Lease::query()->withoutGlobalScope('workspace')->get())->toHaveCount(2)
        // The status history is anchored to its lease by the composite
        // (workspace_id, lease_id) FK — a cross-workspace insert is refused.
        ->and(fn () => DB::table('lease_status_history')->insert([
            'workspace_id' => $other->id,
            'lease_id' => $this->draftedLease->id,
            'new_status' => 'active',
            'created_at' => now(),
        ]))->toThrow(QueryException::class);
});
