<?php

declare(strict_types=1);

use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Acquisition\Services\InquiryLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\DepositService;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Leases\Services\SignatureService;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Services\ListingLifecycle;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Notifications\Notifications\MaintenanceSubmittedNotification;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Profiles\Services\ProfileLifecycle;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Services\PropertyLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Services\ViewingLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase R9 — the INTEGRATED WALKTHROUGH: the full demo dataset seeded,
 * then a second owner's property driven through the REAL pipelines end to
 * end — registration → approval → listing → inquiry → viewing → feedback
 * → application → lease → signatures → activation → schedules → payments
 * → allocations → deposit → fee → payout → maintenance — asserting the
 * cross-domain invariants at every seam (the assignment's R9 objective:
 * prove the schema works as ONE system).
 */
beforeEach(function () {
    // Deterministic contract PDF (the R7 fixture pattern) — the activation
    // walk must never depend on a network service.
    app()->bind(ContractPdfEngine::class, fn () => new class implements ContractPdfEngine
    {
        public function render(string $html, string $title): string
        {
            return 'PDF-BYTES::'.sha1($html).'::'.strlen($html);
        }
    });

    // The FULL demo dataset (assignment §5): workspace + branches + people
    // + properties + listings + acquisition + viewings + lease + finance
    // + maintenance — the walkthrough's world. Seeded with the REAL
    // notification pipeline (no fake): the demo walks' delivery telemetry
    // is part of the dataset.
    $this->seed(DatabaseSeeder::class);

    $this->workspace = Workspace::query()
        ->where('slug', config('workspaces.default_workspace_slug', 'default'))
        ->firstOrFail();

    // Permission-gated walks (payout approval) resolve against the team.
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $this->specialist = User::query()->where('email', 'specialist@example.test')->firstOrFail();
    $this->manager = User::query()->where('email', 'manager@example.test')->firstOrFail();
    $this->client2 = User::query()->where('email', 'client-2@example.test')->firstOrFail();

    // The walkthrough story runs on the Malé branch (the demo staff's own).
    $this->branch = Branch::query()->where('workspace_id', $this->workspace->id)->where('slug', 'male')->firstOrFail();

    // The demo island anchors the branch derivation deterministically.
    $this->islandId = Property::query()->firstOrFail()->island_id;
    $this->propertyTypeId = DB::table('property_types')->first()->id;
});

function walkthroughOwner(): array
{
    // A SECOND owner, onboarded through the real profile walk: the factory
    // default is a PENDING profile (verifyOwner does the activation).
    $ownerProfile = OwnerProfile::factory()->inWorkspace(test()->workspace)->create([
        'phone_verified_at' => now(),
    ]);
    app(ProfileLifecycle::class)->verifyOwner($ownerProfile, test()->specialist);

    return [$ownerProfile, $ownerProfile->user];
}

it('walks one property through every domain and holds the cross-domain invariants', function () {
    // The walkthrough's own sends are asserted with a fake (the dataset's
    // telemetry was already written during the seed above).
    Notification::fake();

    // ── The seeded dataset is the world ────────────────────────────────
    $demoLease = Lease::query()
        ->where('workspace_id', $this->workspace->id)->where('status', LeaseStatus::Active->value)->first();
    $demoListing = PropertyListing::query()
        ->where('property_unit_id', $demoLease->property_unit_id)->first();
    expect($demoLease)->not->toBeNull()
        ->and($demoListing?->availability_status->value)->toBe('rented')
        ->and($demoLease->securityDeposit()->exists())->toBeTrue();

    // ── R2: registration → review → approval (property + unit + ownership) ──
    [$ownerProfile, $ownerUser] = walkthroughOwner();

    $registration = PropertyRegistration::factory()->createOne([
        'workspace_id' => $this->workspace->id,
        'owner_profile_id' => $ownerProfile->id,
        'branch_id' => $this->branch->id,
        'property_type_id' => $this->propertyTypeId,
        'island_id' => $this->islandId,
        'room_count' => 2,
        'bathroom_count' => 1,
        'target_monthly_rent' => '12000.00',
    ]);

    $lifecycle = app(PropertyLifecycle::class);
    $lifecycle->submit($registration, $ownerUser);
    $lifecycle->review($registration->refresh(), $this->specialist);
    $property = $lifecycle->approve($registration->refresh(), $this->manager);

    expect($property->branch_id)->toBe($this->branch->id)
        ->and($property->units()->count())->toBe(1)
        ->and($registration->refresh()->approved_property_id)->toBe($property->id)
        // The 100% ownership row rode the approval transaction.
        ->and(PropertyOwnership::query()->where('property_id', $property->id)->whereNull('valid_until')->where('owner_profile_id', $ownerProfile->id)->exists())->toBeTrue();

    $unit = $property->units()->firstOrFail();

    // ── R3: the offer (draft → published/available) ────────────────────
    $listing = PropertyListing::factory()->forUnit($unit)->createOne([
        'workspace_id' => $this->workspace->id,
        'monthly_rent' => '12000.00',
        'minimum_lease_months' => 12,
    ]);
    app(ListingLifecycle::class)->publish($listing, $this->specialist);

    expect($listing->refresh()->publication_status->value)->toBe('published')
        ->and($listing->availability_status->value)->toBe('available');

    // ── R4: the portal inquiry (identified) → converted by the viewing ──
    $client2Profile = $this->client2->clientProfileIn($this->workspace);
    expect($client2Profile)->not->toBeNull();

    $inquiry = app(InquiryLifecycle::class)->create($this->workspace, [
        'source' => 'web',
        'clientProfile' => $client2Profile,
        'listing' => $listing,
        'subject' => 'Interested in the new Malé flat',
        'message' => 'When can I view it?',
    ], null);

    expect($inquiry->status->value)->toBe('new');

    // ── R5: the viewing (the inquiry converts with it) + the feedback ──
    $viewing = app(ViewingLifecycle::class)->schedule(
        $listing,
        $client2Profile,
        now()->addDays(3)->setTime(10, 0),
        null,
        $this->specialist,
        $inquiry,
        'Portal inquiry follow-up.',
    );

    expect($viewing->status->value)->toBe('scheduled')
        ->and($inquiry->refresh()->status->value)->toBe('converted');

    app(ViewingLifecycle::class)->assignEscort($viewing->refresh(), $this->specialist);
    // BR-44: completion requires the interested flag AT MINIMUM — the
    // structured feedback rides the completion call.
    app(ViewingLifecycle::class)->complete($viewing->refresh(), $this->specialist, now(), [
        'interested' => true,
        'sentiment' => 'positive',
        'comments' => 'Loved the light; price feels high for the area.',
    ]);
    $feedback = app(ViewingLifecycle::class)->recordFeedback($viewing->refresh(), [
        'interested' => true,
        'ownerSummary' => 'Client is engaged; expects a small rent concession.',
    ], $this->specialist);

    expect($feedback->interested)->toBeTrue()
        ->and($feedback->owner_summary)->not->toBeNull();

    // ── R4: the application → review → approval (BR-32/33 gates run) ────
    $application = app(ApplicationLifecycle::class)->submit($listing->refresh(), $client2Profile, [
        'source' => 'client_portal',
        'requestedStartDate' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        'requestedDurationMonths' => 12,
    ]);
    app(ApplicationLifecycle::class)->beginReview($application, $this->specialist);
    app(ApplicationLifecycle::class)->approve($application->refresh(), $this->specialist, 'Walkthrough approval — references verified.');

    // The listing is RESERVED by the approved application.
    expect($listing->refresh()->availability_status->value)->toBe('reserved');

    // ── R6: the lease → manager approval → freeze → dual signatures → activation ──
    $leaseLifecycle = app(LeaseLifecycle::class);
    $lease = $leaseLifecycle->draftFromApplication($application->refresh(), $this->specialist, [
        'startDate' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        'durationMonths' => 12,
        'monthlyRent' => '12000.00',
        'advanceAmount' => '12000.00',
        'securityDepositAmount' => '12000.00',
        'paymentFrequency' => 'monthly',
    ]);

    $leaseLifecycle->approve($lease, $this->manager);
    $leaseLifecycle->sendForSignatures($lease->refresh(), $this->specialist);

    $document = $lease->refresh()->documents()->orderByDesc('document_version')->first();
    $signatureService = app(SignatureService::class);
    foreach (['owner', 'client'] as $role) {
        $signature = $document->signatures()->where('signer_role', $role)->sole();
        $signatureService->sign($signature, $signature->signer, [
            'method' => 'typed_name',
            'typedName' => $signature->signer->fullName(),
        ]);
    }

    // ── The R7 seam: activation lays the ledger atomically ─────────────
    $leaseLifecycle->activate($lease->refresh(), $this->specialist);
    $lease = $lease->refresh();

    expect($lease->status)->toBe(LeaseStatus::Active)
        // Cross-domain invariant #1: the offer is RENTED by the lease.
        ->and($listing->refresh()->availability_status->value)->toBe('rented')
        ->and($application->refresh()->status->value)->toBe('converted_to_lease')
        ->and($lease->schedules()->count())->toBe(13) // advance + 12 months
        ->and($lease->securityDeposit()->exists())->toBeTrue();

    // ── R7: money through the real walks ───────────────────────────────
    $advance = $lease->schedules()->where('charge_kind', 'advance_rent')->firstOrFail();
    $month1 = $lease->schedules()->where('charge_kind', 'monthly_rent')->orderBy('period_month')->firstOrFail();

    $recorder = app(PaymentRecorder::class);
    $allocations = app(AllocationService::class);
    $deposits = app(DepositService::class);

    // The advance receipt, allocated to its schedule.
    $advanceReceipt = $recorder->record($lease, $this->specialist, [
        'amount' => '12000.00',
        'method' => 'bank_transfer',
        'paidAt' => $lease->start_date->toDateString(),
        'externalReference' => 'WALK-ADV-1',
    ]);
    $allocations->allocate($advanceReceipt, $this->specialist, [$advance->id => '12000.00']);

    // Cross-domain invariant #2: settlement is DERIVED (BR-73).
    expect($advance->refresh()->status->value)->toBe('settled')
        ->and($advance->settled_at)->not->toBeNull();

    // The deposit container: a received movement (§17.5.6 discipline).
    $deposit = $lease->securityDeposit()->sole();
    $deposits->recordMovement($deposit, $this->specialist, DepositTransactionType::Deposit, '12000.00', null, 'Walkthrough deposit slip #1');
    $deposit->refresh();

    // Month-1 rent, paid in full.
    $month1Receipt = $recorder->record($lease, $this->specialist, [
        'amount' => '12000.00',
        'method' => 'bank_deposit',
        'paidAt' => $month1->due_date->toDateString(),
        'externalReference' => 'WALK-M1-1',
    ]);
    $allocations->allocate($month1Receipt, $this->specialist, [$month1->id => '12000.00']);

    expect($month1->refresh()->status->value)->toBe('settled')
        ->and((string) $deposit->balance)->toBe('12000.00')
        // Invariant #3: the cached totals equal Σ movements.
        ->and((string) $deposit->total_deposited)->toBe('12000.00');

    // The agreement-driven fee (BR-75/U5): NO agreement is a LOUD refusal —
    // never a universal-commission fallback.
    $period = $lease->start_date->format('Y-m');
    expect(fn () => app(FeeCalculator::class)->calculate($lease, $period, $this->specialist))
        ->toThrow(ValidationException::class);

    // The month-1 payout: calculated → approved, items reconcile (invariant #4).
    PropertyManagementAgreement::factory()->active()->percentageFee(7.5)->createOne([
        'property_id' => $property->id,
        'owner_profile_id' => $ownerProfile->id,
        'created_by_user_id' => $this->manager->id,
    ]);
    $fee = app(FeeCalculator::class)->calculate($lease, $period, $this->specialist);
    expect((string) $fee->computed_amount)->toBe('1800.00'); // 7.5% of the period's net cash (24000)

    $payout = app(PayoutCalculator::class)->calculate($lease, $period, $this->specialist);
    app(PayoutCalculator::class)->approve($payout->refresh(), $this->manager);

    $payout->refresh();
    $items = $payout->items()->get();
    expect($payout->status->value)->toBe('approved')
        ->and((string) $payout->gross_rent)->toBe('24000.00')
        ->and((string) $payout->fees_total)->toBe('1800.00')
        ->and((string) $payout->net_amount)->toBe('22200.00')
        ->and((float) $items->where('item_type', 'rent')->sum('amount') == (float) $payout->gross_rent)->toBeTrue()
        ->and($items->count())->toBe(3); // advance + month-1 rent items + the fee item

    // ── R8: maintenance over the active lease ──────────────────────────
    $maintenance = app(MaintenanceLifecycle::class);
    $request = $maintenance->submit($property, $this->client2, [
        'category' => 'electrical',
        'priority' => 'high',
        'title' => 'Bedroom socket sparking',
        'description' => 'The bedroom wall socket sparks when plugging in the heater.',
    ]);

    $maintenance->triage($request, $this->specialist, 'Electrician booked.');
    $maintenance->assign($request->refresh(), $this->specialist, $this->specialist);
    $maintenance->progress($request->refresh(), $this->specialist, 'Socket replaced; circuit tested.', 'public');
    $maintenance->progress($request->refresh(), $this->specialist, 'Wiring in the wall looks aged — flagged for the owner.', 'internal');
    $maintenance->resolve($request->refresh(), $this->specialist, 'Socket replaced and certified; breaker tested.');
    $maintenance->close($request->refresh(), $this->client2);

    $cost = $maintenance->recordCost($request->refresh(), $this->specialist, [
        'amount' => '450.00',
        'description' => 'Socket replacement labour + parts',
    ]);
    $maintenance->approveCost($cost->refresh(), $this->manager);

    $request->refresh();
    expect($request->status->value)->toBe('closed')
        ->and($request->branch_id)->toBe($this->branch->id)
        // The reporter is the lease's client: the active-lease context rides.
        ->and($request->lease_id)->toBe($lease->id)
        ->and($cost->refresh()->approved_at)->not->toBeNull();

    // Invariant #5: BR-82 — the internal note never reaches the client payload.
    $clientUpdates = $request->updatesFor('client');
    expect($clientUpdates)->toHaveCount(2)
        ->and($clientUpdates->map(fn ($u) => $u->visibility->value)->unique()->all())->toBe(['public']);

    // Invariant #6: the audit trail exists per domain's own convention
    // (BR-86): the activity log for the lifecycle subjects; the append-only
    // status history for the money (the R7 doctrine).
    $aliases = DB::table('activity_log')->whereIn('subject_type', ['lease', 'maintenance_request'])
        ->pluck('subject_type')->unique()->values();
    expect($aliases)->toContain('lease')
        ->and($aliases)->toContain('maintenance_request')
        ->and(DB::table('owner_payout_status_history')->where('owner_payout_id', $payout->id)->orderBy('id')->pluck('to_status')->all())
        ->toBe(['calculated', 'approved'])
        ->and($lease->statusHistory()->pluck('new_status')->contains('active'))->toBeTrue();

    // The notification layer: the maintenance submission reached the owner
    // and branch staff (BR-81) — through the delivery-logged channel.
    Notification::assertSentTo($ownerUser, MaintenanceSubmittedNotification::class);
});

it('proves the R8 phase added its slice to the seeded dataset (the assignment §5 story)', function () {
    // The demo dataset's own maintenance story: the ACTIVE lease's client
    // reported the resolved plumbing request with one approved cost.
    $requests = MaintenanceRequest::query()->where('workspace_id', $this->workspace->id)->get();
    expect($requests)->toHaveCount(1);

    $request = $requests->sole();
    expect($request->status->value)->toBe('resolved')
        ->and($request->branch_id)->toBe($this->branch->id)
        ->and($request->lease_id)->not->toBeNull()
        ->and($request->updates()->where('visibility', 'internal')->exists())->toBeTrue()
        ->and($request->updates()->where('visibility', 'public')->exists())->toBeTrue()
        ->and($request->costs()->whereNotNull('approved_at')->exists())->toBeTrue();

    // The delivery telemetry rode the REAL walks (submission + payment
    // receipts + the finance ledger's notifications).
    expect(DB::table('notification_delivery_logs')->count())->toBeGreaterThan(0);
});
