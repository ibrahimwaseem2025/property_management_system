<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Jobs\RunMatchmakerJob;
use App\Domains\Acquisition\Models\ApplicationStatusHistory;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\InquiryStatusHistory;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Acquisition\Services\InquiryLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Support\Events\ResourceChanged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * W1 — the ACQUISITION HTTP surface (01-ACQUISITION-HTTP.md §G matrix),
 * test-first over the four controllers: branch-scoped reads (UD-01 via
 * BranchAccess), the InquiryLifecycle / ApplicationLifecycle transitions
 * over HTTP with business failures mapped to 422, the matchmaker run
 * dispatch, the identity-based client portal, the 404-pattern isolation
 * (foreign workspace AND foreign branch), ownership denials, privacy
 * payload keys and the resource-change broadcast.
 *
 * The BLOCKED `PATCH /matches/{propertyMatch}/status` route is
 * intentionally absent (no service writer for PropertyMatch follow-up
 * status) — it is deliberately NOT asserted here beyond a documented
 * skip: no route, no controller method, no FormRequest.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    // The W1 page components land with the frontend slices — the HTTP
    // contract (status, payload shape, authZ) is what this suite pins.
    config(['inertia.testing.ensure_pages_exist' => false]);

    $this->workspace = createWorkspace('acq-w1', 'Housing_4_Raajje');
    $this->branchA = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'hulhumale', 'name' => 'Hulhumalé']);

    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');

    $this->staff = User::factory()->create();
    joinWorkspace($this->staff, $this->workspace, 'Staff');
    $this->staff->branches()->attach($this->branchA->id);

    $this->receptionist = User::factory()->create();
    joinWorkspace($this->receptionist, $this->workspace, 'Receptionist');
    $this->receptionist->branches()->attach($this->branchA->id);

    $this->clientUser = User::factory()->create();
    joinWorkspace($this->clientUser, $this->workspace, 'Client');
    $this->client = w1Client($this->workspace, $this->clientUser, ['branch_id' => $this->branchA->id]);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, $path);
});

// ── Fixtures ────────────────────────────────────────────────────────────────

function w1Client(Workspace $workspace, User $user, array $overrides = []): ClientProfile
{
    return ClientProfile::factory()->active()->inWorkspace($workspace)->createOne([
        'user_id' => $user->id,
        'phone_verified_at' => now(),
        ...$overrides,
    ]);
}

function w1Listing(Workspace $workspace, ?Branch $branch = null): PropertyListing
{
    $property = Property::factory()->inWorkspace($workspace)->createOne([
        'branch_id' => $branch?->id ?? Branch::factory()->createOne(['workspace_id' => $workspace->id])->id,
    ]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();

    return PropertyListing::factory()->forUnit($unit)->published()->createOne();
}

function w1Application(PropertyListing $listing, ClientProfile $client, array $overrides = []): RentalApplication
{
    return app(ApplicationLifecycle::class)->submit($listing, $client, array_merge([
        'requestedStartDate' => now()->addDays(10)->toDateString(),
        'requestedDurationMonths' => 12,
    ], $overrides));
}

function w1ApplicationPayload(PropertyListing $listing, array $overrides = []): array
{
    return array_merge([
        'listing_id' => $listing->id,
        'requested_start_date' => now()->addDays(10)->toDateString(),
        'requested_duration_months' => 12,
        'message' => 'Non-smoker, no pets, stable income.',
    ], $overrides);
}

function w1Inquiry(Workspace $workspace, Branch $branch, array $overrides = []): ClientInquiry
{
    return ClientInquiry::factory()->inWorkspace($workspace)->createOne(array_merge([
        'branch_id' => $branch->id,
    ], $overrides));
}

function w1Match(Workspace $workspace, PropertyListing $listing, ClientProfile $client, array $overrides = []): PropertyMatch
{
    return PropertyMatch::factory()->createOne(array_merge([
        'workspace_id' => $workspace->id,
        'match_run_id' => null,
        'client_profile_id' => $client->id,
        'client_preference_id' => null,
        'listing_id' => $listing->id,
        'property_unit_id' => $listing->property_unit_id,
    ], $overrides));
}

// ── Inquiries ───────────────────────────────────────────────────────────────

it('redirects a guest away from the staff inquiry queue', function () {
    $this->get(($this->url)('/inquiries'))->assertRedirect();
});

it('refuses the inquiry index without a view or manage permission (403)', function () {
    $this->actingAs($this->clientUser)->get(($this->url)('/inquiries'))->assertForbidden();
});

it('refuses a denied inquiry row on show (404, not 403)', function () {
    $inquiry = w1Inquiry($this->workspace, $this->branchA);

    $this->actingAs($this->clientUser)->get(($this->url)("/inquiries/{$inquiry->id}"))->assertNotFound();
});

it('lists inquiries with the paginated shape and filters', function () {
    w1Inquiry($this->workspace, $this->branchA, ['subject' => 'Looking for a studio']);
    w1Inquiry($this->workspace, $this->branchA, ['status' => 'closed']);

    $this->actingAs($this->admin)
        ->get(($this->url)('/inquiries'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Acquisition/Inquiries/Index')
            ->has('inquiries.data', 2)
            ->has('inquiries.current_page')
            ->has('inquiries.last_page')
            ->has('inquiries.total')
            ->has('inquiries.per_page')
            ->where('can_manage', true));

    $this->actingAs($this->admin)
        ->get(($this->url)('/inquiries?status=closed'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('inquiries.data', 1));

    $this->actingAs($this->admin)
        ->get(($this->url)('/inquiries?q=studio'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('inquiries.data', 1)
            ->where('inquiries.data.0.subject', 'Looking for a studio'));
});

it('scopes the inquiry index to the assigned branches and never leaks via the branch filter (UD-01)', function () {
    w1Inquiry($this->workspace, $this->branchA);
    w1Inquiry($this->workspace, $this->branchB);

    $this->actingAs($this->staff)
        ->get(($this->url)('/inquiries'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('inquiries.data', 1)
            ->where('inquiries.data.0.branch.id', $this->branchA->id)
            ->where('visible_branches', fn ($branches) => count($branches) === 1));

    // A foreign branch filter cannot widen the allow-list.
    $this->actingAs($this->staff)
        ->get(($this->url)('/inquiries?branch_id='.$this->branchB->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('inquiries.data', []));

    // The admin sees both branches.
    $this->actingAs($this->admin)
        ->get(($this->url)('/inquiries'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('inquiries.data', 2));
});

it('404s a foreign-workspace inquiry on show', function () {
    $foreign = createWorkspace('acq-w1-foreign');
    $foreignBranch = Branch::factory()->createOne(['workspace_id' => $foreign->id]);
    $inquiry = w1Inquiry($foreign, $foreignBranch);

    $this->actingAs($this->staff)->get(($this->url)("/inquiries/{$inquiry->id}"))->assertNotFound();
});

it('404s a cross-branch inquiry for restricted staff but serves the admin', function () {
    $inquiry = w1Inquiry($this->workspace, $this->branchB);

    $this->actingAs($this->staff)->get(($this->url)("/inquiries/{$inquiry->id}"))->assertNotFound();
    $this->actingAs($this->admin)->get(($this->url)("/inquiries/{$inquiry->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Acquisition/Inquiries/Show')
            ->where('inquiry.id', $inquiry->id));
});

it('stores an anonymous walk-in over HTTP with a reference and history row (and broadcasts)', function () {
    Event::fake([ResourceChanged::class]);

    $this->actingAs($this->receptionist)
        ->post(($this->url)('/inquiries'), [
            'source' => 'walk_in',
            'contact_name' => 'Aishath Manika',
            'contact_phone' => '+960 777-123456',
            'subject' => 'Walk-in: looking for a studio',
        ])
        ->assertRedirect();

    $inquiry = ClientInquiry::query()->where('contact_name', 'Aishath Manika')->sole();
    expect($inquiry->status)->toBe(InquiryStatus::New)
        ->and($inquiry->branch_id)->toBe($this->branchA->id)
        ->and($inquiry->inquiry_reference)->toMatch('/^INQ-ML-\d{5}$/')
        ->and(InquiryStatusHistory::query()->where('inquiry_id', $inquiry->id)->count())->toBe(1);

    Event::assertDispatched(fn (ResourceChanged $event): bool => $event->resource === 'inquiries'
        && $event->action === 'created'
        && $event->id === $inquiry->id
        && $event->workspaceId === $this->workspace->id);
});

it('refuses an inquiry that identifies nobody (422)', function () {
    $this->actingAs($this->receptionist)
        ->postJson(($this->url)('/inquiries'), ['subject' => 'Anonymous, unreachable'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['contact_name']);
});

it('refuses a restricted staff member routing an inquiry to a foreign branch (404)', function () {
    $this->actingAs($this->staff)
        ->post(($this->url)('/inquiries'), [
            'branch_id' => $this->branchB->id,
            'contact_name' => 'Hussain Rasheed',
            'contact_phone' => '+960 777-000000',
        ])
        ->assertNotFound();
});

it('identifies an inquiry exactly once; a second identify is a 422, not a 500', function () {
    $inquiry = w1Inquiry($this->workspace, $this->branchA);

    $this->actingAs($this->staff)
        ->post(($this->url)("/inquiries/{$inquiry->id}/identify"), ['client_profile_id' => $this->client->id])
        ->assertRedirect();

    expect($inquiry->refresh()->client_profile_id)->toBe($this->client->id);

    $otherUser = User::factory()->create();
    joinWorkspace($otherUser, $this->workspace, 'Client');
    $other = w1Client($this->workspace, $otherUser);

    $this->actingAs($this->staff)
        ->postJson(($this->url)("/inquiries/{$inquiry->id}/identify"), ['client_profile_id' => $other->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['client_profile_id']);
});

it('refuses identifying with a foreign-workspace client profile (422)', function () {
    $inquiry = w1Inquiry($this->workspace, $this->branchA);
    $foreign = createWorkspace('acq-w1-fw');
    $foreignUser = User::factory()->create();
    joinWorkspace($foreignUser, $foreign, 'Client');
    $foreignClient = w1Client($foreign, $foreignUser);

    $this->actingAs($this->staff)
        ->postJson(($this->url)("/inquiries/{$inquiry->id}/identify"), ['client_profile_id' => $foreignClient->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['client_profile_id']);
});

it('assigns an inquiry to a workspace member and records the walk', function () {
    $inquiry = w1Inquiry($this->workspace, $this->branchA);

    $this->actingAs($this->staff)
        ->post(($this->url)("/inquiries/{$inquiry->id}/assign"), ['assigned_to_user_id' => $this->staff->id])
        ->assertRedirect();

    expect($inquiry->refresh()->status)->toBe(InquiryStatus::Assigned)
        ->and($inquiry->assigned_to_user_id)->toBe($this->staff->id)
        ->and(InquiryStatusHistory::query()->where('inquiry_id', $inquiry->id)->where('new_status', 'assigned')->count())->toBe(1);
});

it('progresses and closes an inquiry, refusing a closed restart (422)', function () {
    $inquiry = w1Inquiry($this->workspace, $this->branchA);

    $this->actingAs($this->staff)->post(($this->url)("/inquiries/{$inquiry->id}/assign"), ['assigned_to_user_id' => $this->staff->id])->assertRedirect();
    $this->actingAs($this->staff)->post(($this->url)("/inquiries/{$inquiry->id}/progress"))->assertRedirect();

    expect($inquiry->refresh()->status)->toBe(InquiryStatus::InProgress);

    // A close WITHOUT a reason is a validation failure, nothing changed.
    $this->actingAs($this->staff)
        ->postJson(($this->url)("/inquiries/{$inquiry->id}/close"), [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    $this->actingAs($this->staff)->post(($this->url)("/inquiries/{$inquiry->id}/close"), ['reason' => 'Client unreachable'])->assertRedirect();

    expect($inquiry->refresh()->status)->toBe(InquiryStatus::Closed);

    // The terminal status cannot restart — 422, never a 500.
    $this->actingAs($this->staff)
        ->postJson(($this->url)("/inquiries/{$inquiry->id}/progress"))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status']);
});

// ── Matches ─────────────────────────────────────────────────────────────────

it('refuses the match queue without manage matches (403) and a denied match row (404)', function () {
    $match = w1Match($this->workspace, w1Listing($this->workspace, $this->branchA), $this->client);

    $this->actingAs($this->receptionist)->get(($this->url)('/matches'))->assertForbidden();
    $this->actingAs($this->clientUser)->get(($this->url)("/matches/{$match->id}"))->assertNotFound();
});

it('scopes the match index through the listing branch (UD-01)', function () {
    w1Match($this->workspace, w1Listing($this->workspace, $this->branchA), $this->client);
    w1Match($this->workspace, w1Listing($this->workspace, $this->branchB), $this->client);

    $this->actingAs($this->staff)
        ->get(($this->url)('/matches'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Acquisition/Matches/Index')
            ->has('matches.data', 1)
            ->where('matches.data.0.listing_branch_id', $this->branchA->id));

    $this->actingAs($this->admin)
        ->get(($this->url)('/matches'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('matches.data', 2));
});

it('does NOT implement the blocked match follow-up status route (no service writer)', function () {
    // 01 §A gap 3: PropertyMatch has no status-transition writer; the
    // PATCH /matches/{propertyMatch}/status route is intentionally absent.
    expect(fn () => route('workspace.matches.status'))->toThrow(InvalidArgumentException::class);
});

it('runs the matchmaker by dispatching the queued job (trigger fixed to manual)', function () {
    Queue::fake();

    $this->actingAs($this->staff)
        ->post(($this->url)('/matches/run'), ['client_profile_id' => $this->client->id])
        ->assertRedirect();

    Queue::assertPushed(RunMatchmakerJob::class, fn (RunMatchmakerJob $job): bool => $job->client->is($this->client)
        && $job->trigger->value === 'manual'
        && $job->staff?->is($this->staff));
});

it('maps a BR-17 matchmaker block to a 422, never a 500', function () {
    // The synchronous test queue surfaces MatchmakerBlocked inline; the
    // controller maps it to a field error exactly like the other
    // transitions (07 §9).
    $unverifiedUser = User::factory()->create();
    joinWorkspace($unverifiedUser, $this->workspace, 'Client');
    $unverified = w1Client($this->workspace, $unverifiedUser, ['branch_id' => $this->branchA->id, 'phone_verified_at' => null]);

    $this->actingAs($this->staff)
        ->postJson(($this->url)('/matches/run'), ['client_profile_id' => $unverified->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['client_profile_id']);
});

it('refuses a match run for a foreign-workspace client profile (422)', function () {
    $foreign = createWorkspace('acq-w1-mfw');
    $foreignUser = User::factory()->create();
    joinWorkspace($foreignUser, $foreign, 'Client');
    $foreignClient = w1Client($foreign, $foreignUser);

    $this->actingAs($this->staff)
        ->postJson(($this->url)('/matches/run'), ['client_profile_id' => $foreignClient->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['client_profile_id']);
});

it('404s a match run for a client on a branch the restricted staff is not assigned to (UD-01)', function () {
    $otherUser = User::factory()->create();
    joinWorkspace($otherUser, $this->workspace, 'Client');
    $other = w1Client($this->workspace, $otherUser, ['branch_id' => $this->branchB->id]);

    $this->actingAs($this->staff)
        ->post(($this->url)('/matches/run'), ['client_profile_id' => $other->id])
        ->assertNotFound();
});

// ── Applications (staff lane) ───────────────────────────────────────────────

it('refuses the application queue without manage applications (403)', function () {
    $this->actingAs($this->receptionist)->get(($this->url)('/applications'))->assertForbidden();
});

it('scopes the application index to the assigned branches and shows the detail to the admin', function () {
    $listingA = w1Listing($this->workspace, $this->branchA);
    $listingB = w1Listing($this->workspace, $this->branchB);
    w1Application($listingA, $this->client);
    $otherUser = User::factory()->create();
    joinWorkspace($otherUser, $this->workspace, 'Client');
    w1Application($listingB, w1Client($this->workspace, $otherUser));

    $this->actingAs($this->staff)
        ->get(($this->url)('/applications'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Acquisition/Applications/Index')
            ->has('applications.data', 1)
            ->where('applications.data.0.branch.id', $this->branchA->id));

    $this->actingAs($this->admin)
        ->get(($this->url)('/applications'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('applications.data', 2));
});

it('404s a foreign-workspace application on show', function () {
    $foreign = createWorkspace('acq-w1-afw');
    $foreignListing = w1Listing($foreign);
    $foreignUser = User::factory()->create();
    joinWorkspace($foreignUser, $foreign, 'Client');
    $application = w1Application($foreignListing, w1Client($foreign, $foreignUser));

    $this->actingAs($this->staff)->get(($this->url)("/applications/{$application->id}"))->assertNotFound();
});

it('404s a cross-branch application for restricted staff but serves the admin', function () {
    $listing = w1Listing($this->workspace, $this->branchB);
    $application = w1Application($listing, $this->client);

    $this->actingAs($this->staff)->get(($this->url)("/applications/{$application->id}"))->assertNotFound();
    $this->actingAs($this->admin)->get(($this->url)("/applications/{$application->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Acquisition/Applications/Show')
            ->where('application.id', $application->id));
});

it('starts a review over HTTP and records the reviewer and history (and broadcasts)', function () {
    Event::fake([ResourceChanged::class]);

    $application = w1Application(w1Listing($this->workspace, $this->branchA), $this->client);

    $this->actingAs($this->admin)
        ->post(($this->url)("/applications/{$application->id}/review"))
        ->assertRedirect();

    expect($application->refresh()->status)->toBe(ApplicationStatus::UnderReview)
        ->and($application->reviewed_by_user_id)->toBe($this->admin->id)
        ->and(ApplicationStatusHistory::query()->where('application_id', $application->id)->count())->toBe(2);

    Event::assertDispatched(fn (ResourceChanged $event): bool => $event->resource === 'applications'
        && $event->action === 'updated'
        && $event->id === $application->id);
});

it('approves an application and reserves the offer with a listing history row', function () {
    $listing = w1Listing($this->workspace, $this->branchA);
    $application = w1Application($listing, $this->client);
    app(ApplicationLifecycle::class)->beginReview($application, $this->admin);

    $this->actingAs($this->admin)
        ->post(($this->url)("/applications/{$application->id}/approve"), ['note' => 'Solid applicant'])
        ->assertRedirect();

    expect($application->refresh()->status)->toBe(ApplicationStatus::Approved)
        ->and($listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Reserved)
        ->and(ListingStatusHistory::query()->where('listing_id', $listing->id)->where('new_status', 'reserved')->count())->toBe(1);
});

it('refuses approving when the offer is no longer available (422)', function () {
    $listing = w1Listing($this->workspace, $this->branchA);
    $firstUser = User::factory()->create();
    joinWorkspace($firstUser, $this->workspace, 'Client');
    $first = w1Application($listing, w1Client($this->workspace, $firstUser), ['requestedStartDate' => now()->addDays(10)->toDateString()]);

    // The second application must be submitted BEFORE the first one is
    // approved (the approval reserves the offer, and a live listing is
    // required to submit).
    $secondUser = User::factory()->create();
    joinWorkspace($secondUser, $this->workspace, 'Client');
    $second = w1Application($listing, w1Client($this->workspace, $secondUser, ['phone_verified_at' => null]), ['requestedStartDate' => now()->addDays(11)->toDateString()]);

    app(ApplicationLifecycle::class)->beginReview($first, $this->admin);
    app(ApplicationLifecycle::class)->beginReview($second, $this->admin);
    app(ApplicationLifecycle::class)->approve($first, $this->admin); // holds the reservation now

    $this->actingAs($this->admin)
        ->postJson(($this->url)("/applications/{$second->id}/approve"))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status']);
});

it('requires a reason to reject and stamps the decision', function () {
    $application = w1Application(w1Listing($this->workspace, $this->branchA), $this->client);
    app(ApplicationLifecycle::class)->beginReview($application, $this->admin);

    $this->actingAs($this->admin)
        ->postJson(($this->url)("/applications/{$application->id}/reject"), [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    $this->actingAs($this->admin)
        ->post(($this->url)("/applications/{$application->id}/reject"), ['reason' => 'Unit leased elsewhere'])
        ->assertRedirect();

    expect($application->refresh()->status)->toBe(ApplicationStatus::Rejected)
        ->and($application->decision_reason)->toBe('Unit leased elsewhere');
});

it('requests information and resumes the review loop with a mandatory note', function () {
    $application = w1Application(w1Listing($this->workspace, $this->branchA), $this->client);
    app(ApplicationLifecycle::class)->beginReview($application, $this->admin);

    $this->actingAs($this->admin)
        ->postJson(($this->url)("/applications/{$application->id}/request-information"), [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['note']);

    $this->actingAs($this->admin)
        ->post(($this->url)("/applications/{$application->id}/request-information"), ['note' => 'Please share income documents'])
        ->assertRedirect();

    expect($application->refresh()->status)->toBe(ApplicationStatus::AdditionalInformationRequired);

    $this->actingAs($this->admin)
        ->post(($this->url)("/applications/{$application->id}/resume-review"))
        ->assertRedirect();

    expect($application->refresh()->status)->toBe(ApplicationStatus::UnderReview);
});

it('refuses an illegal ST-03 transition over HTTP with a 422, never a 500', function () {
    // submitted → approved is NOT in the approved transition map.
    $application = w1Application(w1Listing($this->workspace, $this->branchA), $this->client);

    $this->actingAs($this->admin)
        ->postJson(($this->url)("/applications/{$application->id}/approve"))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status']);
});

it('withdraws an approved application over the staff lane and releases the reservation', function () {
    $listing = w1Listing($this->workspace, $this->branchA);
    $application = w1Application($listing, $this->client);
    app(ApplicationLifecycle::class)->beginReview($application, $this->admin);
    app(ApplicationLifecycle::class)->approve($application, $this->admin);

    $this->actingAs($this->admin)
        ->post(($this->url)("/applications/{$application->id}/withdraw"), ['reason' => 'Client chose another unit'])
        ->assertRedirect();

    expect($application->refresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available)
        ->and(ListingStatusHistory::query()->where('listing_id', $listing->id)->where('new_status', 'available')->count())->toBe(1);
});

// ── Applications (client lane) ──────────────────────────────────────────────

it('lets the client submit an application from the portal with the source forced', function () {
    $listing = w1Listing($this->workspace, $this->branchA);
    $otherUser = User::factory()->create();
    joinWorkspace($otherUser, $this->workspace, 'Client');
    $other = w1Client($this->workspace, $otherUser);

    // A client-supplied source AND a foreign client_profile_id are both
    // ignored: the applicant is the authenticated identity (01 §D).
    $this->actingAs($this->clientUser)
        ->post(($this->url)('/my/applications'), w1ApplicationPayload($listing, [
            'source' => 'staff_match',
            'client_profile_id' => $other->id,
        ]))
        ->assertRedirect();

    $application = RentalApplication::query()->where('listing_id', $listing->id)->sole();
    expect($application->client_profile_id)->toBe($this->client->id)
        ->and($application->source->value)->toBe('client_portal')
        ->and($application->status)->toBe(ApplicationStatus::Submitted)
        ->and($application->application_reference)->toMatch('/^APP-ML-\d{5}$/')
        ->and(ApplicationStatusHistory::query()->where('application_id', $application->id)->count())->toBe(1);
});

it('refuses a client submission without an own client profile (422)', function () {
    $staffOnly = User::factory()->create();
    joinWorkspace($staffOnly, $this->workspace, 'Staff');
    $staffOnly->branches()->attach($this->branchA->id);

    $this->actingAs($staffOnly)
        ->postJson(($this->url)('/my/applications'), w1ApplicationPayload(w1Listing($this->workspace, $this->branchA)))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['client_profile_id']);
});

it('refuses a submission on a non-live listing (422)', function () {
    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branchA->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $draft = PropertyListing::factory()->forUnit($unit)->createOne(); // draft = not published

    $this->actingAs($this->clientUser)
        ->postJson(($this->url)('/my/applications'), w1ApplicationPayload($draft))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['listing_id']);
});

it('refuses a past start date and an out-of-bounds duration (422)', function () {
    $listing = w1Listing($this->workspace, $this->branchA);

    $this->actingAs($this->clientUser)
        ->postJson(($this->url)('/my/applications'), w1ApplicationPayload($listing, ['requested_start_date' => now()->subDay()->toDateString()]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['requested_start_date']);

    // BR-53: the bounds are service gates (settings min 1 / max 120).
    $this->actingAs($this->clientUser)
        ->postJson(($this->url)('/my/applications'), w1ApplicationPayload($listing, ['requested_duration_months' => 121]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['requested_duration_months']);
});

it('refuses a second OPEN application on the same unit (BR-33, 422)', function () {
    $listing = w1Listing($this->workspace, $this->branchA);
    w1Application($listing, $this->client);

    $this->actingAs($this->clientUser)
        ->postJson(($this->url)('/my/applications'), w1ApplicationPayload($listing))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['listing_id']);
});

it('refuses a submission once the BR-32 open cap is reached (422)', function () {
    AppSetting::current()->update(['max_open_applications_per_client' => 1]);

    w1Application(w1Listing($this->workspace, $this->branchA), $this->client);

    $secondListing = w1Listing($this->workspace, $this->branchA);

    $this->actingAs($this->clientUser)
        ->postJson(($this->url)('/my/applications'), w1ApplicationPayload($secondListing))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['client_profile_id']);
});

it('shows ONLY the applicant own applications on the portal index', function () {
    $ownListing = w1Listing($this->workspace, $this->branchA);
    w1Application($ownListing, $this->client);

    $otherUser = User::factory()->create();
    joinWorkspace($otherUser, $this->workspace, 'Client');
    $otherListing = w1Listing($this->workspace, $this->branchA);
    w1Application($otherListing, w1Client($this->workspace, $otherUser));

    $this->actingAs($this->clientUser)
        ->get(($this->url)('/my/applications'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Acquisition/Applications/ClientIndex')
            ->has('applications.data', 1)
            ->where('applications.data.0.id', RentalApplication::query()->where('listing_id', $ownListing->id)->sole()->id));
});

it('404s another client application on show and withdraw (ownership denial)', function () {
    $otherUser = User::factory()->create();
    joinWorkspace($otherUser, $this->workspace, 'Client');
    $application = w1Application(w1Listing($this->workspace, $this->branchA), w1Client($this->workspace, $otherUser));

    $this->actingAs($this->clientUser)->get(($this->url)("/my/applications/{$application->id}"))->assertNotFound();
    $this->actingAs($this->clientUser)->post(($this->url)("/my/applications/{$application->id}/withdraw"), ['reason' => 'Nope'])->assertNotFound();
});

it('serves the applicant own application WITHOUT staff internals (privacy payload keys)', function () {
    $application = w1Application(w1Listing($this->workspace, $this->branchA), $this->client, ['message' => 'My note']);
    app(ApplicationLifecycle::class)->beginReview($application, $this->admin);

    $this->actingAs($this->clientUser)
        ->get(($this->url)("/my/applications/{$application->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Acquisition/Applications/ClientShow')
            ->where('application.id', $application->id)
            ->where('application.status', 'under_review')
            ->has('application.listing')
            ->missing('application.assigned_to')
            ->missing('application.reviewed_by')
            ->missing('application.assigned_to_user_id')
            ->missing('application.reviewed_by_user_id')
            ->missing('application.branch')
            ->missing('application.status_history'));
});

it('lets the client withdraw their OWN open application (BR-36)', function () {
    $application = w1Application(w1Listing($this->workspace, $this->branchA), $this->client);

    $this->actingAs($this->clientUser)
        ->post(($this->url)("/my/applications/{$application->id}/withdraw"), ['reason' => 'Found another home'])
        ->assertRedirect();

    expect($application->refresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($application->decision_reason)->toBe('Found another home')
        ->and(ApplicationStatusHistory::query()->where('application_id', $application->id)->where('new_status', 'withdrawn')->count())->toBe(1);
});

it('redirects a guest away from the client portal surface', function () {
    $this->get(($this->url)('/my/applications'))->assertRedirect();
});
