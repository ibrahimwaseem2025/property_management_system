<?php

declare(strict_types=1);

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Models\LeaseStatusHistory;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Leases\Services\SignatureService;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Support\Events\ResourceChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * W3 — the LEASE HTTP surface, test-first (docs/architecture/http-backend-plan/
 * 03-LEASES-HTTP.md §G): branch-scoped reads (UD-01), the ST-05 walk over HTTP
 * with business failures mapped to 422, the four-eyes rule, BR-54/55/56,
 * the tamper guard, nested-binding guards, document authorization and the
 * portal privacy payloads (staff identifiers excluded, pre-signature owner
 * redaction).
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);
    $this->seed(PropertyTypeSeeder::class);

    // The deterministic contract-PDF fake (the Gotenberg engine never runs
    // in tests — AGENTS.md).
    app()->bind(ContractPdfEngine::class, fn () => new class implements ContractPdfEngine
    {
        public function render(string $html, string $title): string
        {
            return 'PDF-BYTES::'.sha1($html).'::'.strlen($html);
        }
    });

    $this->workspace = createWorkspace('male-w3', 'Housing_4_Raajje');
    $this->branchA = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male-a', 'name' => 'Malé']);
    $this->branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'hulhumale-b', 'name' => 'Hulhumalé']);

    $this->admin = User::factory()->createOne();
    joinWorkspace($this->admin, $this->workspace, 'Admin');

    $this->staff = User::factory()->createOne();
    joinWorkspace($this->staff, $this->workspace, 'Staff');
    $this->staff->branches()->attach($this->branchA->id);

    $this->manager = User::factory()->createOne();
    joinWorkspace($this->manager, $this->workspace, 'Branch Manager');
    $this->manager->branches()->attach($this->branchA->id);

    $this->receptionist = User::factory()->createOne();
    joinWorkspace($this->receptionist, $this->workspace, 'Receptionist');
    $this->receptionist->branches()->attach($this->branchA->id);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, '/leases'.$path);
});

// ── Fixtures ────────────────────────────────────────────────────────────────────

/**
 * A full property stack on ONE branch with distinct owner/client users and
 * profiles (the portal identity paths ride these rows).
 */
function w3Stack(Workspace $workspace, Branch $branch): array
{
    $ownerUser = User::factory()->createOne();
    joinWorkspace($ownerUser, $workspace, 'Owner');
    $ownerProfile = OwnerProfile::factory()->active()->createOne([
        'workspace_id' => $workspace->id,
        'user_id' => $ownerUser->id,
    ]);

    $clientUser = User::factory()->createOne();
    joinWorkspace($clientUser, $workspace, 'Client');
    $clientProfile = ClientProfile::factory()->active()->createOne([
        'workspace_id' => $workspace->id,
        'user_id' => $clientUser->id,
        'phone_verified_at' => now(),
    ]);

    $property = Property::factory()->inWorkspace($workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $listing = PropertyListing::factory()->forUnit($unit)->published()->createOne([
        'owner_profile_id' => $ownerProfile->id,
        'monthly_rent' => '15000.00',
    ]);

    return [
        'ownerUser' => $ownerUser,
        'ownerProfile' => $ownerProfile,
        'clientUser' => $clientUser,
        'clientProfile' => $clientProfile,
        'property' => $property,
        'unit' => $unit,
        'listing' => $listing,
    ];
}

/**
 * The R4 walk: submit → review → APPROVED (BR-50's precondition).
 */
function w3ApprovedApplication(array $stack, User $staff, ?string $startDate = null): RentalApplication
{
    $lifecycle = app(ApplicationLifecycle::class);
    $application = $lifecycle->submit($stack['listing'], $stack['clientProfile'], [
        'source' => 'client_portal',
        'requestedStartDate' => $startDate ?? now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        'requestedDurationMonths' => 12,
    ]);
    $lifecycle->beginReview($application, $staff);
    $lifecycle->approve($application, $staff);

    return $application;
}

/**
 * A DRAFT lease on the stack (walked by the service — the HTTP tests pin the
 * HTTP layer, not the walk itself).
 */
function w3DraftLease(array $stack, User $executingStaff, ?RentalApplication $application = null): Lease
{
    $application ??= w3ApprovedApplication($stack, $executingStaff);

    return app(LeaseLifecycle::class)->draftFromApplication($application, $executingStaff, [
        'startDate' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        'durationMonths' => 12,
        'monthlyRent' => '15000.00',
    ]);
}

/**
 * A lease out for signatures: approved (BR-52) + document v1 + two pending
 * signature placeholders.
 */
function w3SentLease(array $stack, User $executingStaff, User $manager): Lease
{
    $lease = w3DraftLease($stack, $executingStaff);
    app(LeaseLifecycle::class)->approve($lease, $manager);
    app(LeaseLifecycle::class)->sendForSignatures($lease, $executingStaff);

    return $lease->refresh();
}

/**
 * A lease with BOTH signatures recorded (fully_signed_at stamped, BR-56
 * gate open) — still in partially_signed.
 */
function w3FullySignedLease(array $stack, User $executingStaff, User $manager): Lease
{
    $lease = w3SentLease($stack, $executingStaff, $manager);
    $document = $lease->documents()->orderByDesc('document_version')->firstOrFail();
    $service = app(SignatureService::class);

    foreach (['owner', 'client'] as $role) {
        $signature = $document->signatures()->where('signer_role', $role)->sole();
        $service->sign($signature, $signature->signer, [
            'method' => 'typed_name',
            'typedName' => $signature->signer->fullName(),
        ]);
    }

    return $lease->refresh();
}

// ── Index / show / history ──────────────────────────────────────────────────────

it('redirects a guest away from the staff lease index', function () {
    $this->get(($this->url)())->assertRedirect('/login');
});

it('refuses the staff lease index without a lease permission', function () {
    $outsider = User::factory()->createOne();
    joinWorkspace($outsider, $this->workspace, 'Client');

    $this->actingAs($outsider)->get(($this->url)())->assertForbidden();
});

it('lists leases branch-scoped (UD-01) and never leaks via the branch filter', function () {
    $stackA = w3Stack($this->workspace, $this->branchA);
    $stackB = w3Stack($this->workspace, $this->branchB);
    w3DraftLease($stackA, $this->staff);
    w3DraftLease($stackB, $this->staff);

    // Restricted staff: only branchA, and a foreign branch filter is empty.
    $this->actingAs($this->staff)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leases.data', 1)
            ->where('leases.data.0.branch.id', $this->branchA->id));

    $this->actingAs($this->staff)
        ->get(($this->url)('?branch_id='.$this->branchB->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('leases.data', []));

    // The admin is unrestricted and sees both branches.
    $this->actingAs($this->admin)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leases.data', 2));
});

it('filters the staff index by status and search', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    $this->actingAs($this->staff)
        ->get(($this->url)('?status=active'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('leases.data', []));

    $this->actingAs($this->staff)
        ->get(($this->url)('?status=draft&q='.$lease->lease_reference))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leases.data', 1)
            ->where('leases.data.0.lease_reference', $lease->lease_reference)
            ->where('leases.data.0.status', 'draft'));
});

it('404s a foreign-workspace lease on show and history', function () {
    $foreign = createWorkspace('foreign-w3');
    $foreignStaff = User::factory()->createOne();
    joinWorkspace($foreignStaff, $foreign, 'Staff');
    $foreignBranch = Branch::factory()->createOne(['workspace_id' => $foreign->id]);
    $lease = w3DraftLease(w3Stack($foreign, $foreignBranch), $foreignStaff);

    $this->actingAs($this->staff)->get(($this->url)("/{$lease->id}"))->assertNotFound();
    $this->actingAs($this->staff)->get(($this->url)("/{$lease->id}/history"))->assertNotFound();
});

it('404s a cross-branch lease for restricted staff but serves the unrestricted admin', function () {
    $stack = w3Stack($this->workspace, $this->branchB);
    $lease = w3DraftLease($stack, $this->staff);

    $this->actingAs($this->staff)->get(($this->url)("/{$lease->id}"))->assertNotFound();

    $this->actingAs($this->admin)
        ->get(($this->url)("/{$lease->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('lease.id', $lease->id));
});

it('serves the lease detail with documents, signatures and gates', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$lease->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lease.id', $lease->id)
            ->where('lease.status', 'awaiting_signatures')
            ->has('documents', 1)
            ->has('signatures', 2)
            ->where('can_manage', true)
            ->where('can_approve', false));
});

it('serves the status history page', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    expect(LeaseStatusHistory::query()->where('lease_id', $lease->id)->count())->toBe(1);

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$lease->id}/history"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('history', 1)
            ->where('lease.lease_reference', $lease->lease_reference));
});

// ── Draft from application (BR-50) ──────────────────────────────────────────────

it('drafts a lease from an approved application over HTTP and records the walk', function () {
    Event::fake([ResourceChanged::class]);

    $stack = w3Stack($this->workspace, $this->branchA);
    $application = w3ApprovedApplication($stack, $this->staff);

    $this->actingAs($this->staff)
        ->post(($this->url)(), [
            'application_id' => $application->id,
            'start_date' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
            'duration_months' => 12,
            'monthly_rent' => '15000.00',
            'advance_amount' => '15000.00',
            'security_deposit_amount' => '10000.00',
            'payment_frequency' => 'monthly',
            'council_registration_ref' => 'COUNCIL-001',
            'parties' => [
                ['party_role' => 'guarantor', 'client_profile_id' => $stack['clientProfile']->id],
            ],
        ])
        ->assertRedirect();

    $lease = Lease::query()->where('application_id', $application->id)->sole();
    expect($lease->status)->toBe(LeaseStatus::Draft)
        ->and($lease->lease_reference)->toMatch('/^LSE-/')
        ->and($lease->executing_staff_user_id)->toBe($this->staff->id)
        ->and($lease->parties()->where('party_role', 'guarantor')->exists())->toBeTrue()
        ->and(LeaseStatusHistory::query()->where('lease_id', $lease->id)->count())->toBe(1);

    Event::assertDispatched(ResourceChanged::class);
});

it('422s an invalid draft payload', function () {
    $this->actingAs($this->staff)
        ->postJson(($this->url)(), ['start_date' => 'not-a-date'])
        ->assertJsonValidationErrors(['application_id', 'start_date', 'duration_months']);
});

it('422s drafting from an application that is not approved (BR-50)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);

    // The listing is reserved by the approved flow's absence here — stamp a
    // pending application directly (mirrors LeaseLifecycleTest).
    $pending = RentalApplication::query()->make([])->forceFill([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-W3-00001',
        'listing_id' => $stack['listing']->id,
        'property_unit_id' => $stack['listing']->property_unit_id,
        'client_profile_id' => $stack['clientProfile']->id,
        'branch_id' => $this->branchA->id,
        'source' => 'staff_match',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);
    $pending->save();

    $this->actingAs($this->staff)
        ->post(($this->url)(), [
            'application_id' => $pending->id,
            'start_date' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
            'duration_months' => 12,
        ])
        ->assertSessionHasErrors('status');

    expect(Lease::query()->where('application_id', $pending->id)->exists())->toBeFalse();
});

it('422s a draft from a foreign-workspace application', function () {
    $foreign = createWorkspace('foreign-w3b');
    $foreignStaff = User::factory()->createOne();
    joinWorkspace($foreignStaff, $foreign, 'Staff');
    $foreignStack = w3Stack($foreign, Branch::factory()->createOne(['workspace_id' => $foreign->id]));
    $application = w3ApprovedApplication($foreignStack, $foreignStaff);

    $this->actingAs($this->staff)
        ->postJson(($this->url)(), [
            'application_id' => $application->id,
            'start_date' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
            'duration_months' => 12,
        ])
        ->assertJsonValidationErrors(['application_id']);
});

it('refuses the draft without the manage permission (403) and off-branch (404)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $application = w3ApprovedApplication($stack, $this->staff);
    $payload = [
        'application_id' => $application->id,
        'start_date' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        'duration_months' => 12,
    ];

    // Receptionist holds `view leases` only.
    $this->actingAs($this->receptionist)->post(($this->url)(), $payload)->assertForbidden();

    // The staff member is not assigned to the application's branch.
    $stackB = w3Stack($this->workspace, $this->branchB);
    $applicationB = w3ApprovedApplication($stackB, $this->staff);

    $this->actingAs($this->staff)
        ->post(($this->url)(), [
            'application_id' => $applicationB->id,
            'start_date' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
            'duration_months' => 12,
        ])
        ->assertNotFound();
});

// ── Approval (BR-52 four-eyes) ──────────────────────────────────────────────────

it('approves a draft over HTTP and stamps the manager', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    $this->actingAs($this->manager)->post(($this->url)("/{$lease->id}/approve"))->assertRedirect();

    expect($lease->refresh()->approved_by_user_id)->toBe($this->manager->id)
        ->and($lease->approved_at)->not->toBeNull();
});

it('refuses the self-approval of the executing staff with a 422 (four-eyes)', function () {
    // The manager drafts the lease (so they ARE the executing staff), then
    // tries to approve it themselves — the service refusal is a 422.
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->manager);

    $this->actingAs($this->manager)
        ->post(($this->url)("/{$lease->id}/approve"))
        ->assertSessionHasErrors('status');

    expect($lease->refresh()->approved_by_user_id)->toBeNull()
        ->and($lease->status)->toBe(LeaseStatus::Draft);
});

it('404s the approval for a staff member without the approve permission', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    $this->actingAs($this->staff)->post(($this->url)("/{$lease->id}/approve"))->assertNotFound();
});

it('422s re-approval of a non-draft lease', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);

    $this->actingAs($this->manager)
        ->post(($this->url)("/{$lease->id}/approve"))
        ->assertSessionHasErrors('status');
});

// ── Send / revise / contract (BR-54 / BR-55) ────────────────────────────────────

it('422s send-for-signatures before the manager approval (BR-52)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$lease->id}/send-for-signatures"))
        ->assertSessionHasErrors('status');

    expect($lease->refresh()->status)->toBe(LeaseStatus::Draft)
        ->and($lease->documents()->count())->toBe(0);
});

it('sends for signatures over HTTP: v1 document + two pending placeholders', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);
    app(LeaseLifecycle::class)->approve($lease, $this->manager);

    $this->actingAs($this->staff)->post(($this->url)("/{$lease->id}/send-for-signatures"))->assertRedirect();

    $lease->refresh();
    expect($lease->status)->toBe(LeaseStatus::AwaitingSignatures)
        ->and($lease->documents()->count())->toBe(1)
        ->and($lease->documents()->first()->document_version)->toBe(1)
        ->and($lease->signatures()->where('status', 'pending')->count())->toBe(2);
});

it('bumps the contract version and voids pending signatures on revise (BR-55)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);

    expect($lease->signatures()->where('status', 'pending')->count())->toBe(2);

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$lease->id}/revise"), ['monthly_rent' => '17500.00'])
        ->assertRedirect();

    $lease->refresh();
    expect($lease->status)->toBe(LeaseStatus::Draft)
        ->and((float) $lease->monthly_rent)->toBe(17500.0)
        ->and($lease->documents()->count())->toBe(2)
        ->and($lease->documents()->max('document_version'))->toBe(2)
        // The superseded version's rows are VOIDED; the NEW version carries
        // fresh pending placeholders for both roles.
        ->and($lease->signatures()->where('status', 'voided')->count())->toBe(2)
        ->and($lease->signatures()->where('status', 'pending')->count())->toBe(2);
});

it('regenerates the contract into the next sequential version', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);

    $this->actingAs($this->staff)->post(($this->url)("/{$lease->id}/contract"))->assertRedirect();

    expect($lease->refresh()->documents()->count())->toBe(2)
        ->and($lease->documents()->orderByDesc('document_version')->first()->document_version)->toBe(2);
});

it('422s a second live lease on the same unit (BR-54)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    w3SentLease($stack, $this->staff, $this->manager);

    // A rival APPROVED application on the SAME unit, stamped directly (a
    // fresh client — BR-33 is per client; the portal submit gate would
    // refuse a second open application against the reserved listing).
    $rivalClient = ClientProfile::factory()->active()->createOne([
        'workspace_id' => $this->workspace->id,
        'phone_verified_at' => now(),
    ]);
    $rivalApplication = RentalApplication::query()->make([])->forceFill([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-W3-RIVAL',
        'listing_id' => $stack['listing']->id,
        'property_unit_id' => $stack['listing']->property_unit_id,
        'client_profile_id' => $rivalClient->id,
        'branch_id' => $this->branchA->id,
        'source' => 'staff_match',
        'requested_start_date' => now()->addMonthNoOverflow()->startOfMonth()->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'approved',
        'submitted_at' => now(),
    ]);
    $rivalApplication->save();

    $rivalLease = w3DraftLease($stack, $this->staff, $rivalApplication);
    app(LeaseLifecycle::class)->approve($rivalLease, $this->manager);

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$rivalLease->id}/send-for-signatures"))
        ->assertSessionHasErrors('property_unit_id');
});

// ── Signatures ──────────────────────────────────────────────────────────────────

function w3SignatureUrl(Workspace $workspace, Lease $lease, LeaseSignature $signature): string
{
    return workspaceUrl($workspace, "/leases/{$lease->id}/documents/{$signature->lease_document_id}/signatures/{$signature->id}/sign");
}

it('lets the owner sign their own row over HTTP and walks the lease to partially_signed', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $document = $lease->documents()->firstOrFail();
    $signature = $document->signatures()->where('signer_role', 'owner')->sole();

    $this->actingAs($stack['ownerUser'])
        ->post(w3SignatureUrl($this->workspace, $lease, $signature), [
            'method' => 'typed_name',
            'typed_name' => $stack['ownerUser']->fullName(),
            'consent_text_version' => 'v1',
        ])
        ->assertRedirect();

    expect($signature->refresh()->status->value)->toBe('signed')
        ->and($signature->typed_name)->toBe($stack['ownerUser']->fullName())
        ->and($signature->ip_address)->not->toBeNull()
        ->and($lease->refresh()->status)->toBe(LeaseStatus::PartiallySigned)
        ->and($lease->fully_signed_at)->toBeNull();
});

it('completes the dual signature over HTTP and stamps fully_signed_at (BR-56 gate)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $document = $lease->documents()->firstOrFail();

    $ownerSignature = $document->signatures()->where('signer_role', 'owner')->sole();
    $this->actingAs($stack['ownerUser'])
        ->post(w3SignatureUrl($this->workspace, $lease, $ownerSignature), [
            'method' => 'typed_name',
            'typed_name' => $stack['ownerUser']->fullName(),
        ])
        ->assertRedirect();

    $clientSignature = $document->signatures()->where('signer_role', 'client')->sole();
    $this->actingAs($stack['clientUser'])
        ->post(w3SignatureUrl($this->workspace, $lease, $clientSignature), [
            'method' => 'drawn',
            'drawn_png' => base64_encode('PNG-BYTES-W3'),
        ])
        ->assertRedirect();

    expect($clientSignature->refresh()->signature_method->value)->toBe('drawn')
        ->and($clientSignature->signature_file_item_id)->not->toBeNull()
        ->and($lease->refresh()->fully_signed_at)->not->toBeNull();
});

it('422s a signature without the method payload', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $signature = $lease->documents()->firstOrFail()->signatures()->where('signer_role', 'owner')->sole();

    $this->actingAs($stack['ownerUser'])
        ->postJson(w3SignatureUrl($this->workspace, $lease, $signature), [])
        ->assertJsonValidationErrors(['method']);
});

it('denies a proxy signature (404, own row only)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $ownerSignature = $lease->documents()->firstOrFail()->signatures()->where('signer_role', 'owner')->sole();

    // The CLIENT cannot sign the OWNER's row — not their own signature row.
    $this->actingAs($stack['clientUser'])
        ->post(w3SignatureUrl($this->workspace, $lease, $ownerSignature), [
            'method' => 'typed_name',
            'typed_name' => 'Fraudulent Name',
        ])
        ->assertNotFound();

    expect($ownerSignature->refresh()->status->value)->toBe('pending');
});

it('refuses signing against a tampered document hash with a 422', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $document = $lease->documents()->firstOrFail();
    $signature = $document->signatures()->where('signer_role', 'owner')->sole();

    // Tamper with the stored hash UNDER the model guard (query builder).
    DB::table('lease_documents')->where('id', $document->id)->update(['document_hash' => 'tampered-hash']);

    $this->actingAs($stack['ownerUser'])
        ->post(w3SignatureUrl($this->workspace, $lease, $signature), [
            'method' => 'typed_name',
            'typed_name' => $stack['ownerUser']->fullName(),
        ])
        ->assertSessionHasErrors('signature');

    expect($signature->refresh()->status->value)->toBe('pending');
});

it('declines a pending signature with a reason and refuses a re-sign (422)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $signature = $lease->documents()->firstOrFail()->signatures()->where('signer_role', 'client')->sole();
    $signUrl = w3SignatureUrl($this->workspace, $lease, $signature);
    $declineUrl = workspaceUrl($this->workspace, "/leases/{$lease->id}/documents/{$signature->lease_document_id}/signatures/{$signature->id}/decline");

    $this->actingAs($stack['clientUser'])
        ->post($declineUrl, ['reason' => 'Terms changed, need to review'])
        ->assertRedirect();

    expect($signature->refresh()->status->value)->toBe('declined')
        ->and($signature->decline_reason)->toBe('Terms changed, need to review');

    // A declined row cannot be signed again — the service refusal is a 422.
    $this->actingAs($stack['clientUser'])
        ->post($signUrl, ['method' => 'typed_name', 'typed_name' => $stack['clientUser']->fullName()])
        ->assertSessionHasErrors('signature');
});

it('refuses signing a signature whose lease is not out for signatures (422)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff); // still draft

    // Stamp a document + placeholder directly (the placeholders only exist
    // after send; the point here is the lease-state gate).
    $document = LeaseDocument::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $lease->id,
        'document_version' => 1,
        'document_type' => 'contract',
        'terms_snapshot' => ['monthly_rent' => '15000.00'],
        'is_final' => false,
        'created_by_user_id' => $this->staff->id,
    ]);
    $signature = LeaseSignature::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $lease->id,
        'lease_document_id' => $document->id,
        'signer_user_id' => $stack['clientUser']->id,
        'client_profile_id' => $stack['clientProfile']->id,
        'signer_role' => 'client',
        'status' => 'pending',
        'document_hash_at_signing' => $document->document_hash,
    ]);

    $this->actingAs($stack['clientUser'])
        ->post(w3SignatureUrl($this->workspace, $lease, $signature), [
            'method' => 'typed_name',
            'typed_name' => $stack['clientUser']->fullName(),
        ])
        ->assertSessionHasErrors('signature');
});

// ── Activation / terminate / cancel / renew ─────────────────────────────────────

it('422s the activation before both signatures (BR-56)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$lease->id}/activate"))
        ->assertSessionHasErrors('status');

    expect($lease->refresh()->status)->toBe(LeaseStatus::AwaitingSignatures);
});

it('activates a fully signed lease over HTTP and refuses the second activation', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3FullySignedLease($stack, $this->staff, $this->manager);

    $this->actingAs($this->staff)->post(($this->url)("/{$lease->id}/activate"))->assertRedirect();

    $lease->refresh();
    expect($lease->status)->toBe(LeaseStatus::Active)
        ->and($lease->activated_at)->not->toBeNull()
        ->and($lease->schedules()->exists())->toBeTrue()
        ->and($lease->securityDeposit()->exists())->toBeTrue();

    // Single activation: the repeat is a business failure (422), not a 500.
    $this->actingAs($this->staff)
        ->post(($this->url)("/{$lease->id}/activate"))
        ->assertSessionHasErrors('status');
});

it('terminates with manager authority and a mandatory reason', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3FullySignedLease($stack, $this->staff, $this->manager);
    app(LeaseLifecycle::class)->activate($lease->refresh(), $this->staff);

    // Staff hold `manage leases` but NOT `approve leases` (BR-58) → 404.
    $this->actingAs($this->staff)->post(($this->url)("/{$lease->id}/terminate"), ['reason' => 'x'])->assertNotFound();

    // Missing reason → validation failure.
    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$lease->id}/terminate"), [])
        ->assertJsonValidationErrors(['reason']);

    $this->actingAs($this->manager)
        ->post(($this->url)("/{$lease->id}/terminate"), ['reason' => 'Tenant breach of contract'])
        ->assertRedirect();

    expect($lease->refresh()->status)->toBe(LeaseStatus::Terminated)
        ->and($lease->termination_reason)->toBe('Tenant breach of contract')
        ->and($lease->terminated_at)->not->toBeNull();
});

it('cancels an unsigned lease with a reason', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$lease->id}/cancel"), ['reason' => 'Client withdrew'])
        ->assertRedirect();

    expect($lease->refresh()->status)->toBe(LeaseStatus::Cancelled);
});

it('renews an active lease into a chained successor draft (BR-59)', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3FullySignedLease($stack, $this->staff, $this->manager);
    app(LeaseLifecycle::class)->activate($lease->refresh(), $this->staff);

    $this->actingAs($this->staff)->post(($this->url)("/{$lease->id}/renew"))->assertRedirect();

    $successor = Lease::query()->where('renewed_from_lease_id', $lease->id)->sole();
    expect($successor->status)->toBe(LeaseStatus::Draft)
        ->and($successor->start_date->toDateString())->toBe($lease->refresh()->end_date->addDay()->toDateString());
});

it('422s a renewal from a non-active lease', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$lease->id}/renew"))
        ->assertSessionHasErrors('status');
});

// ── Documents ───────────────────────────────────────────────────────────────────

it('serves the document page and the authorized download to staff', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $document = $lease->documents()->firstOrFail();

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$lease->id}/documents/{$document->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('document.id', $document->id)
            ->where('document.document_version', 1));

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$lease->id}/documents/{$document->id}/download"))
        ->assertOk();
});

it('authorizes the document download for the lease parties and 404s non-parties', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);
    $document = $lease->documents()->firstOrFail();
    $downloadUrl = ($this->url)("/{$lease->id}/documents/{$document->id}/download");

    // The owner party downloads without any lease permission (identity path).
    $this->actingAs($stack['ownerUser'])->get($downloadUrl)->assertOk();
    $this->actingAs($stack['clientUser'])->get($downloadUrl)->assertOk();

    // A non-party client is a 404, never a leak.
    $outsiderClient = User::factory()->createOne();
    joinWorkspace($outsiderClient, $this->workspace, 'Client');
    $this->actingAs($outsiderClient)->get($downloadUrl)->assertNotFound();
});

it('404s a document from another lease (nested-binding guard)', function () {
    $stackA = w3Stack($this->workspace, $this->branchA);
    $stackB = w3Stack($this->workspace, $this->branchA);
    $leaseA = w3SentLease($stackA, $this->staff, $this->manager);
    $leaseB = w3SentLease($stackB, $this->staff, $this->manager);
    $documentB = $leaseB->documents()->firstOrFail();

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$leaseA->id}/documents/{$documentB->id}"))
        ->assertNotFound();

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$leaseA->id}/documents/{$documentB->id}/download"))
        ->assertNotFound();
});

it('404s a signature nested under the wrong document or lease', function () {
    $stackA = w3Stack($this->workspace, $this->branchA);
    $stackB = w3Stack($this->workspace, $this->branchA);
    $leaseA = w3SentLease($stackA, $this->staff, $this->manager);
    $leaseB = w3SentLease($stackB, $this->staff, $this->manager);
    $signatureB = $leaseB->documents()->firstOrFail()->signatures()->firstOrFail();

    // Wrong lease, right document id → 404.
    $this->actingAs($stackB['clientUser'])
        ->post(w3SignatureUrl($this->workspace, $leaseA, $signatureB), [
            'method' => 'typed_name',
            'typed_name' => 'X',
        ])
        ->assertNotFound();
});

// ── Portal (identity-based; privacy payloads) ───────────────────────────────────

it('serves the portal lease list and show for the own party only', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    // The CLIENT sees their own lease.
    $this->actingAs($stack['clientUser'])
        ->get(workspaceUrl($this->workspace, '/my/leases'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leases.data', 1)
            ->where('leases.data.0.lease_reference', $lease->lease_reference));

    $this->actingAs($stack['clientUser'])
        ->get(workspaceUrl($this->workspace, "/my/leases/{$lease->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('lease.id', $lease->id));

    // Another client's lease is a 404.
    $otherClient = User::factory()->createOne();
    joinWorkspace($otherClient, $this->workspace, 'Client');
    $this->actingAs($otherClient)->get(workspaceUrl($this->workspace, "/my/leases/{$lease->id}"))->assertNotFound();
});

it('keeps staff identifiers out of the portal payload', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3SentLease($stack, $this->staff, $this->manager);

    $this->actingAs($stack['clientUser'])
        ->get(workspaceUrl($this->workspace, "/my/leases/{$lease->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->missing('lease.executing_staff')
            ->missing('lease.approver')
            ->missing('lease.approved_at')
            ->missing('lease.executing_staff_user_id')
            ->missing('lease.approved_by_user_id')
            ->missing('lease.status_history'));
});

it('withholds the tenant identity from the owner payload until fully signed', function () {
    $stack = w3Stack($this->workspace, $this->branchA);
    $lease = w3DraftLease($stack, $this->staff);

    // Pre-signature: the owner payload OMITS the tenant identity entirely
    // (the open shaping rule — no new fields invented).
    $this->actingAs($stack['ownerUser'])
        ->get(workspaceUrl($this->workspace, "/my/leases/{$lease->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->missing('lease.client_profile'));

    // Once fully signed, the tenant identity rides the contract.
    app(LeaseLifecycle::class)->approve($lease, $this->manager);
    app(LeaseLifecycle::class)->sendForSignatures($lease, $this->staff);
    $document = $lease->documents()->firstOrFail();
    $service = app(SignatureService::class);
    foreach (['owner', 'client'] as $role) {
        $signature = $document->signatures()->where('signer_role', $role)->sole();
        $service->sign($signature, $signature->signer, [
            'method' => 'typed_name',
            'typedName' => $signature->signer->fullName(),
        ]);
    }

    $this->actingAs($stack['ownerUser'])
        ->get(workspaceUrl($this->workspace, "/my/leases/{$lease->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lease.fully_signed_at', fn ($value) => $value !== null)
            ->has('lease.client_profile'));
});
