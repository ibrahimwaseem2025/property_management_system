<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedback;
use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use App\Domains\Viewings\Models\ViewingStatusHistory;
use App\Domains\Viewings\Services\ViewingLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use App\Support\Events\ResourceChanged;
use Database\Seeders\ViewingFeedbackCategorySeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/**
 * W2 — the STAFF viewing HTTP surface + the OWNER insights route
 * (02-VIEWINGS-HTTP.md §B/§G): branch-scoped reads (UD-01 via BranchAccess),
 * the ST-04 lifecycle over HTTP with business failures mapped to 422, the
 * BR-44 feedback lane, and the anonymised owner aggregates (UD-17/BR-45).
 * The BLOCKED client portal routes (/my/viewings*) have no policy methods
 * and are intentionally absent — no tests for them either.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);
    $this->seed(ViewingFeedbackCategorySeeder::class);

    $this->workspace = createWorkspace('w2-viewings', 'Housing_4_Raajje');
    $this->branchA = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'hulhumale', 'name' => 'Hulhumalé']);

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

    // A workspace-member escort (the FormRequest closure rule requires
    // membership; the BR-42 collision check is the service's).
    $this->escort = User::factory()->createOne();
    joinWorkspace($this->escort, $this->workspace, 'Staff');
    $this->escort->branches()->attach($this->branchA->id);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, '/viewings'.$path);
    $this->ownerUrl = workspaceUrl($this->workspace, '/owner/viewing-insights');
});

function w2Listing(Branch $branch): PropertyListing
{
    $property = Property::factory()->inWorkspace($branch->workspace_id)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();

    return PropertyListing::factory()->forUnit($unit)->published()->createOne();
}

function w2Client(PropertyListing $listing): ClientProfile
{
    return ClientProfile::factory()->active()->inWorkspace($listing->workspace_id)->createOne(['phone_verified_at' => now()]);
}

function w2FutureTime(int $hours = 24): Carbon
{
    return now()->addHours($hours)->startOfMinute();
}

function w2ScheduleViaService(PropertyListing $listing, ?User $escort = null, ?int $hoursAhead = 24): Viewing
{
    return app(ViewingLifecycle::class)->schedule(
        $listing,
        w2Client($listing),
        w2FutureTime($hoursAhead),
        $escort,
        User::factory()->createOne(),
    );
}

function w2SchedulePayload(PropertyListing $listing, ?ClientProfile $client = null, array $overrides = []): array
{
    return array_merge([
        'listing_id' => $listing->id,
        'client_profile_id' => ($client ?? w2Client($listing))->id,
        'scheduled_at' => w2FutureTime()->format('Y-m-d H:i:s'),
    ], $overrides);
}

// ── Staff index / show ──────────────────────────────────────────────────────

it('redirects guests away from the staff index', function () {
    $this->get(($this->url)())->assertRedirect();
});

it('refuses the staff index without a viewing permission', function () {
    $client = User::factory()->createOne();
    joinWorkspace($client, $this->workspace, 'Client');

    $this->actingAs($client)->get(($this->url)())->assertForbidden();
});

it('scopes the staff index to the assigned branches (UD-01) and never leaks via the branch filter', function () {
    $listingA = w2Listing($this->branchA);
    $listingB = w2Listing($this->branchB);
    w2ScheduleViaService($listingA);
    w2ScheduleViaService($listingB);

    $this->actingAs($this->staff)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('viewings.data', 1)
            ->where('viewings.data.0.branch.id', $this->branchA->id)
            ->where('visible_branches', fn ($branches) => count($branches) === 1));

    // A foreign branch filter cannot widen the allow-list.
    $this->actingAs($this->staff)
        ->get(($this->url)('?branch_id='.$this->branchB->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('viewings.data', []));

    // The admin sees both branches; an unassigned staff member sees NOTHING.
    $this->actingAs($this->admin)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('viewings.data', 2));

    $unassigned = User::factory()->createOne();
    joinWorkspace($unassigned, $this->workspace, 'Staff');

    $this->actingAs($unassigned)
        ->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('viewings.data', []));
});

it('404s a cross-branch viewing for restricted staff but serves the unrestricted admin', function () {
    $crossBranch = w2ScheduleViaService(w2Listing($this->branchB));

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$crossBranch->id}"))
        ->assertNotFound();

    $this->actingAs($this->admin)
        ->get(($this->url)("/{$crossBranch->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Viewings/Show', false)
            ->where('viewing.viewing_reference', $crossBranch->viewing_reference)
            ->has('viewing.status_history', 1));
});

it('404s a foreign-workspace viewing', function () {
    $foreign = createWorkspace('foreign-w2');
    $foreignAdmin = User::factory()->createOne();
    joinWorkspace($foreignAdmin, $foreign, 'Admin');
    $foreignBranch = Branch::factory()->createOne(['workspace_id' => $foreign->id, 'slug' => 'male']);
    $viewing = w2ScheduleViaService(w2Listing($foreignBranch));

    $this->actingAs($this->staff)
        ->get(($this->url)("/{$viewing->id}"))
        ->assertNotFound();
});

// ── Scheduling gates ────────────────────────────────────────────────────────

it('schedules a viewing over HTTP with the allocated reference and a history row', function () {
    $listing = w2Listing($this->branchA);

    $this->actingAs($this->staff)
        ->post(($this->url)(), w2SchedulePayload($listing, null, ['staff_user_id' => $this->escort->id]))
        ->assertRedirect();

    $viewing = Viewing::query()->sole();
    expect($viewing->status->value)->toBe('scheduled')
        ->and($viewing->viewing_reference)->toMatch('/^VW-ML-\d{5}$/')
        ->and($viewing->branch_id)->toBe($this->branchA->id)
        ->and($viewing->staff_user_id)->toBe($this->escort->id)
        ->and(ViewingStatusHistory::query()->where('viewing_id', $viewing->id)->count())->toBe(1);
});

it('converts the originating inquiry when booked with an inquiry id', function () {
    $listing = w2Listing($this->branchA);
    $client = w2Client($listing);
    $inquiry = ClientInquiry::query()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branchA->id,
        'listing_id' => $listing->id,
        'property_id' => $listing->property_id,
        'client_profile_id' => $client->id,
        'inquiry_reference' => 'INQ-ML-00001',
        'source' => 'portal',
    ])->refresh();

    $this->actingAs($this->staff)
        ->post(($this->url)(), w2SchedulePayload($listing, $client, ['inquiry_id' => $inquiry->id]))
        ->assertRedirect();

    expect(InquiryStatus::from($inquiry->refresh()->status->value))->toBe(InquiryStatus::Converted);
});

it('refuses scheduling against a listing that is not live (BR-40) and a past time (BR-41)', function () {
    $listing = w2Listing($this->branchA);
    $listing->forceFill(['availability_status' => 'reserved'])->save();

    $this->actingAs($this->staff)
        ->postJson(($this->url)(), w2SchedulePayload($listing))
        ->assertJsonValidationErrors('listing_id');

    $listing->forceFill(['availability_status' => 'available'])->save();

    $this->actingAs($this->staff)
        ->postJson(($this->url)(), w2SchedulePayload($listing, null, ['scheduled_at' => now()->subHour()->format('Y-m-d H:i:s')]))
        ->assertJsonValidationErrors('scheduled_at');

    expect(Viewing::query()->count())->toBe(0);
});

it('refuses an escort with an overlapping viewing (BR-42)', function () {
    $listing = w2Listing($this->branchA);
    w2ScheduleViaService($listing, $this->escort, 24);

    $second = w2Listing($this->branchA);

    $this->actingAs($this->staff)
        ->postJson(($this->url)(), w2SchedulePayload($second, null, [
            'staff_user_id' => $this->escort->id,
            'scheduled_at' => w2FutureTime(24)->addMinutes(30)->format('Y-m-d H:i:s'),
        ]))
        ->assertJsonValidationErrors('staff_user_id');
});

it('404s scheduling against a foreign-branch listing for restricted staff', function () {
    $foreignBranchListing = w2Listing($this->branchB);

    $this->actingAs($this->staff)
        ->post(($this->url)(), w2SchedulePayload($foreignBranchListing))
        ->assertNotFound();
});

// ── Transitions ─────────────────────────────────────────────────────────────

it('confirms a scheduled viewing and appends the history walk', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA));

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$viewing->id}/confirm"))
        ->assertRedirect();

    expect($viewing->refresh()->status->value)->toBe('confirmed')
        ->and(ViewingStatusHistory::query()->where('viewing_id', $viewing->id)->orderBy('id')->pluck('new_status')->all())
        ->toBe(['scheduled', 'confirmed']);
});

it('reschedules to a free future slot and re-checks the past gate (BR-41)', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA));
    $newTime = w2FutureTime(48);

    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$viewing->id}/reschedule"), ['scheduled_at' => $newTime->format('Y-m-d H:i:s')])
        ->assertRedirect();

    expect($viewing->refresh()->status->value)->toBe('rescheduled')
        ->and($viewing->scheduled_at->equalTo($newTime))->toBeTrue();

    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$viewing->id}/reschedule"), ['scheduled_at' => now()->subMinutes(5)->format('Y-m-d H:i:s')])
        ->assertJsonValidationErrors('scheduled_at');
});

it('cancels with a mandatory reason and records it', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA));

    $this->actingAs($this->staff)
        ->postJson(($this->url)("/{$viewing->id}/cancel"), [])
        ->assertJsonValidationErrors('reason');

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$viewing->id}/cancel"), ['reason' => 'Client called in sick'])
        ->assertRedirect();

    expect($viewing->refresh()->status->value)->toBe('cancelled')
        ->and($viewing->cancellation_reason)->toBe('Client called in sick')
        ->and(ViewingStatusHistory::query()->where('viewing_id', $viewing->id)->count())->toBe(2);
});

it('marks a no-show', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA));

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$viewing->id}/no-show"), ['reason' => 'Client never arrived'])
        ->assertRedirect();

    expect($viewing->refresh()->status->value)->toBe('no_show')
        ->and($viewing->completed_at)->toBeNull();
});

it('maps an illegal transition to a 422, never a 500', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA));
    app(ViewingLifecycle::class)->cancel($viewing, $this->staff, 'Owner withdrew the offer');

    $this->actingAs($this->staff)
        ->postJson(($this->url)("/{$viewing->id}/confirm"))
        ->assertJsonValidationErrors('status');

    expect($viewing->refresh()->status->value)->toBe('cancelled');
});

// ── Complete + feedback (BR-42 evidence / BR-44 minimum) ────────────────────

it('refuses completion without an escort (BR-42 evidence rule) with a 422', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA), null, 24);

    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$viewing->id}/complete"), ['feedback' => ['interested' => true]])
        ->assertJsonValidationErrors('status');

    expect($viewing->refresh()->status->value)->toBe('scheduled');
});

it('refuses completion without the BR-44 feedback minimum', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA), $this->escort, 24);

    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$viewing->id}/complete"), [])
        ->assertJsonValidationErrors('feedback');

    expect($viewing->refresh()->status->value)->toBe('scheduled');
});

it('completes a viewing with inline feedback and stamps completed_at', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA), $this->escort, 24);

    $this->actingAs($this->manager)
        ->post(($this->url)("/{$viewing->id}/complete"), [
            'feedback' => [
                'interested' => true,
                'sentiment' => 'positive',
                'comments' => 'Client liked the layout, asked about parking.',
                'owner_summary' => 'Prospective tenant responded well to the unit.',
            ],
        ])
        ->assertRedirect();

    $viewing->refresh();
    expect($viewing->status->value)->toBe('completed')
        ->and($viewing->completed_at)->not->toBeNull()
        ->and($viewing->feedback)->not->toBeNull()
        ->and($viewing->feedback->interested)->toBeTrue()
        ->and(ViewingStatusHistory::query()->where('viewing_id', $viewing->id)->latest('id')->value('new_status'))
        ->toBe('completed');
});

it('keeps the Receptionist schedule-only: 404 on complete and feedback', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA), $this->escort, 24);

    $this->actingAs($this->receptionist)
        ->postJson(($this->url)("/{$viewing->id}/complete"), ['feedback' => ['interested' => true]])
        ->assertNotFound();

    $this->actingAs($this->receptionist)
        ->postJson(($this->url)("/{$viewing->id}/feedback"), ['interested' => true])
        ->assertNotFound();

    expect($viewing->refresh()->status->value)->toBe('scheduled');
});

it('upserts the feedback as ONE row per viewing with the reason categories', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA), $this->escort, 24);
    app(ViewingLifecycle::class)->complete($viewing, $this->escort, null, [
        'interested' => true,
        'sentiment' => 'positive',
        'comments' => 'First read.',
        'ownerSummary' => 'First summary.',
    ]);

    $priceHigh = ViewingFeedbackCategory::query()->where('code', 'PRICE_HIGH')->sole();

    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$viewing->id}/feedback"), [
            'interested' => false,
            'sentiment' => 'negative',
            'comments' => 'On reflection the client is looking elsewhere.',
            'owner_summary' => 'Follow-up call: client withdrew interest.',
            'category_ids' => [$priceHigh->id],
        ])
        ->assertRedirect();

    expect(ViewingFeedback::query()->where('viewing_id', $viewing->id)->count())->toBe(1)
        ->and($viewing->refresh()->feedback->interested)->toBeFalse()
        ->and($viewing->feedback->comments)->toBe('On reflection the client is looking elsewhere.')
        ->and($viewing->feedback->categories->pluck('code')->all())->toBe(['PRICE_HIGH']);
});

it('rejects an invalid sentiment and an inactive/unknown category with a 422', function () {
    $viewing = w2ScheduleViaService(w2Listing($this->branchA), $this->escort, 24);
    app(ViewingLifecycle::class)->complete($viewing, $this->escort, null, ['interested' => true]);

    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$viewing->id}/feedback"), ['interested' => true, 'sentiment' => 'angry'])
        ->assertJsonValidationErrors('sentiment');

    $this->actingAs($this->manager)
        ->postJson(($this->url)("/{$viewing->id}/feedback"), ['interested' => true, 'category_ids' => [999999]])
        ->assertJsonValidationErrors('category_ids.0');
});

it('broadcasts ResourceChanged on a viewing mutation', function () {
    Event::fake([ResourceChanged::class]);
    $viewing = w2ScheduleViaService(w2Listing($this->branchA));

    $this->actingAs($this->staff)
        ->post(($this->url)("/{$viewing->id}/confirm"))
        ->assertRedirect();

    Event::assertDispatched(ResourceChanged::class, fn (ResourceChanged $event) => $event->resource === 'viewings'
        && $event->action === 'updated'
        && $event->id === $viewing->id
        && $event->workspaceId === $this->workspace->id);
});

// ── Owner insights (UD-17 / BR-45) ──────────────────────────────────────────

function w2CompleteWithFeedback(ViewingLifecycle $lifecycle, PropertyListing $listing, string $verbatim, string $summary, ?string $reasonCode = null): Viewing
{
    $client = ClientProfile::factory()->active()->inWorkspace($listing->workspace_id)->createOne(['phone_verified_at' => now()]);
    $viewing = $lifecycle->schedule($listing, $client, w2FutureTime(12), User::factory()->createOne(), User::factory()->createOne());
    $lifecycle->complete($viewing, $viewing->staff->refresh(), null, [
        'interested' => true,
        'sentiment' => 'positive',
        'comments' => $verbatim,
        'ownerSummary' => $summary,
    ]);

    if ($reasonCode !== null) {
        $category = ViewingFeedbackCategory::query()->where('code', $reasonCode)->sole();
        $viewing->feedback->categories()->sync([$category->id]);
    }

    return $viewing;
}

function w2OwnerContext(Workspace $workspace, Branch $branch): array
{
    $owner = User::factory()->createOne();
    joinWorkspace($owner, $workspace, 'Owner');
    $ownerProfile = OwnerProfile::factory()->active()->createOne(['workspace_id' => $workspace->id, 'user_id' => $owner->id]);

    $property = Property::factory()->inWorkspace($workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $listing = PropertyListing::factory()->forUnit($unit)->published()->createOne(['owner_profile_id' => $ownerProfile->id]);

    return [$owner, $ownerProfile, $listing];
}

it('serves the exact anonymised owner insights payload with no identity leak', function () {
    [$owner, $ownerProfile, $listing] = w2OwnerContext($this->workspace, $this->branchA);

    // Disclose by dropping the threshold to a single response.
    AppSetting::current()->forceFill(['viewing_feedback_min_responses' => 1])->save();
    Cache::flush();

    w2CompleteWithFeedback(app(ViewingLifecycle::class), $listing, 'Verbatim staff note ABC', 'Anonymised owner note XYZ', 'PRICE_HIGH');

    $this->actingAs($owner)
        ->get($this->ownerUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Viewings/OwnerInsights', false)
            ->where('insights.total_viewings_completed', 1)
            ->where('insights.reason_responses', 1)
            ->where('insights.percentages_disclosed', true)
            // Inertia's serialization rounds 100.0 to 100 — compare loosely.
            ->where('insights.reason_percentages', fn ($percentages) => collect($percentages)->all() == ['PRICE_HIGH' => 100.0])
            ->where('insights', function ($insights): bool {
                $payload = collect($insights)->toArray();

                return array_keys($payload) === [
                    'total_viewings_completed',
                    'reason_responses',
                    'min_responses',
                    'percentages_disclosed',
                    'reason_percentages',
                    'timeline',
                ]
                    && array_keys($payload['timeline'][0] ?? []) === ['date', 'interested', 'owner_summary']
                    // The verbatim staff comment and any client identity never cross.
                    && ! str_contains((string) json_encode($payload), 'Verbatim staff note')
                    && ! str_contains((string) json_encode($payload), 'comments')
                    && ! str_contains((string) json_encode($payload), 'client_profile_id');
            }));
});

it('withholds the percentages below the minimum cohort (UD-17)', function () {
    [$owner, , $listing] = w2OwnerContext($this->workspace, $this->branchA);

    w2CompleteWithFeedback(app(ViewingLifecycle::class), $listing, 'Verbatim A', 'Summary A');

    $this->actingAs($owner)
        ->get($this->ownerUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('insights.percentages_disclosed', false)
            ->where('insights.reason_percentages', [])
            ->where('insights.min_responses', 3)
            ->where('insights.timeline', fn ($timeline) => count($timeline) === 1));
});

it('scopes the owner insights to the owner profile identity', function () {
    [$ownerA, , $listingA] = w2OwnerContext($this->workspace, $this->branchA);
    [$ownerB, , $listingB] = w2OwnerContext($this->workspace, $this->branchA);

    AppSetting::current()->forceFill(['viewing_feedback_min_responses' => 1])->save();
    Cache::flush();

    w2CompleteWithFeedback(app(ViewingLifecycle::class), $listingA, 'Verbatim A', 'Summary A');

    $this->actingAs($ownerA)
        ->get($this->ownerUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('insights.total_viewings_completed', 1));

    $this->actingAs($ownerB)
        ->get($this->ownerUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('insights.total_viewings_completed', 0));
});

it('404s the owner insights route for a user without an owner profile', function () {
    // A staff member (permission paths never reach the owner route).
    $this->actingAs($this->staff)->get($this->ownerUrl)->assertNotFound();

    $client = User::factory()->createOne();
    joinWorkspace($client, $this->workspace, 'Client');
    $this->actingAs($client)->get($this->ownerUrl)->assertNotFound();
});
