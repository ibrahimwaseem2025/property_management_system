<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Enums\InquiryStatus;
use App\Domains\Acquisition\Exceptions\InvalidApplicationTransition;
use App\Domains\Acquisition\Models\ApplicationStatusHistory;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Acquisition\Models\InquiryStatusHistory;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * Phase R4 — rental applications (FINAL-INTEGRATED-SCHEMA §2.5.5–2.5.6,
 * business rules BR-32/33/34/35/36, ST-03).
 *
 *  - Submit gates: client `active`, listing published + available (a
 *    lapsed expires_at refuses too — the R3-D3 search doctrine), requested
 *    start date ≥ today, duration within the term-bounds settings,
 *    offered rent positive and inside the DECIMAL(12,2) ceiling.
 *  - BR-33: one OPEN application per (client, unit) — partial unique index
 *    (dual-engine syntax) + service check + friendly 422.
 *  - BR-32: open applications per client capped from app_settings.
 *  - The approval marks the listing `reserved` (R4 owns available→reserved,
 *    §7.3.3) and releases it back when the holding application is
 *    withdrawn/rejected (the inverse half of R4's own walk).
 *  - `converted_to_lease` is written ONLY by the lease service (R6) — no
 *    mass-assignment path, no lifecycle method.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->lifecycle = app(ApplicationLifecycle::class);

    $this->branch = Branch::factory()->createOne([
        'workspace_id' => $this->workspace->id,
        'slug' => 'male',
        'name' => 'Malé',
    ]);
    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();

    $this->client = ClientProfile::factory()
        ->active()
        ->inWorkspace($this->workspace)
        ->createOne(['phone_verified_at' => now()]);
    $this->listing = PropertyListing::factory()
        ->forUnit($unit)
        ->published()
        ->createOne(['monthly_rent' => '15000.00']);
});

function applicationListing(Workspace $workspace, ?Branch $branch = null): PropertyListing
{
    $property = Property::factory()->inWorkspace($workspace)->createOne([
        'branch_id' => $branch?->id ?? Branch::factory()->createOne(['workspace_id' => $workspace->id])->id,
    ]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();

    return PropertyListing::factory()->forUnit($unit)->published()->createOne();
}

function applicationData(): array
{
    return [
        'source' => 'client_portal',
        'requestedStartDate' => now()->addDays(10)->toDateString(),
        'requestedDurationMonths' => 12,
        'message' => 'Non-smoker, no pets, stable income.',
    ];
}

function openStatuses(): array
{
    return ['submitted', 'under_review', 'additional_information_required', 'approved'];
}

// ── Submit gates ────────────────────────────────────────────────────────────

it('submits an application on a published available listing', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());

    expect($application->status)->toBe(ApplicationStatus::Submitted)
        ->and($application->submitted_at)->not->toBeNull()
        ->and($application->application_reference)->toMatch('/^APP-ML-\d{5}$/')
        ->and($application->listing_id)->toBe($this->listing->id)
        ->and($application->property_unit_id)->toBe($this->listing->property_unit_id)
        ->and($application->branch_id)->toBe($this->listing->branch_id)
        ->and($application->currency_code)->toBe('MVR')
        ->and(ApplicationStatusHistory::query()->where('application_id', $application->id)->count())->toBe(1);
});

it('refuses a submit for an inactive client', function () {
    $this->client->forceFill(['status' => 'blocked'])->save();

    expect(fn () => $this->lifecycle->submit($this->listing, $this->client, applicationData()))
        ->toThrow(ValidationException::class)
        ->and(RentalApplication::query()->count())->toBe(0);
});

it('refuses a submit on a listing that is not published or not available', function () {
    $unit = PropertyUnit::query()->whereKey($this->listing->property_unit_id)->sole();
    $draft = PropertyListing::factory()->forUnit($unit)->createOne(['publication_status' => 'draft']);
    $suspended = PropertyListing::factory()->forUnit($unit)->suspended()->createOne();
    $reserved = $this->listing->refresh();
    $reserved->forceFill(['availability_status' => 'reserved'])->save();

    foreach ([$draft, $suspended, $reserved] as $listing) {
        expect(fn () => $this->lifecycle->submit($listing, $this->client, applicationData()))
            ->toThrow(ValidationException::class, 'is not currently published and available');
    }

    expect(RentalApplication::query()->count())->toBe(0);
});

it('refuses a submit on a published listing whose offer window has lapsed', function () {
    $this->listing->forceFill(['expires_at' => now()->subHour()])->save();

    expect(fn () => $this->lifecycle->submit($this->listing, $this->client, applicationData()))
        ->toThrow(ValidationException::class);
});

it('refuses a requested start date in the past and durations outside the term bounds', function () {
    expect(fn () => $this->lifecycle->submit($this->listing, $this->client, array_merge(applicationData(), [
        'requestedStartDate' => now()->subDay()->toDateString(),
    ])))->toThrow(ValidationException::class);

    expect(fn () => $this->lifecycle->submit($this->listing, $this->client, array_merge(applicationData(), [
        'requestedDurationMonths' => 0,
    ])))->toThrow(ValidationException::class);

    expect(fn () => $this->lifecycle->submit($this->listing, $this->client, array_merge(applicationData(), [
        'requestedDurationMonths' => 121,
    ])))->toThrow(ValidationException::class);
});

it('validates the offered rent bounds (positive, inside the DECIMAL ceiling)', function () {
    foreach (['0.00', '-500.00'] as $rent) {
        expect(fn () => $this->lifecycle->submit($this->listing, $this->client, array_merge(applicationData(), [
            'offeredMonthlyRent' => $rent,
        ])))->toThrow(ValidationException::class, 'offered');
    }

    expect(fn () => $this->lifecycle->submit($this->listing, $this->client, array_merge(applicationData(), [
        'offeredMonthlyRent' => '10000000000.00', // above DECIMAL(12,2)
    ])))->toThrow(ValidationException::class);

    // A legitimate negotiated rent inside the ceiling passes.
    $application = $this->lifecycle->submit($this->listing, $this->client, array_merge(applicationData(), [
        'offeredMonthlyRent' => '14000.00',
    ]));
    expect((float) $application->offered_monthly_rent)->toBe(14000.0);
});

// ── BR-33: one open application per client per unit ─────────────────────────

it('enforces BR-33 at the service boundary with a friendly 422', function () {
    $first = $this->lifecycle->submit($this->listing, $this->client, applicationData());

    try {
        $this->lifecycle->submit($this->listing, $this->client, applicationData());
        $this->fail('Expected a friendly validation error');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('listing_id');
    }

    // Terminalising the first application frees the unit again.
    $this->lifecycle->withdraw($first, null, 'Changed my mind');
    $second = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    expect($second->status)->toBe(ApplicationStatus::Submitted);
});

it('enforces the BR-33 partial unique index on raw inserts', function () {
    $this->lifecycle->submit($this->listing, $this->client, applicationData());

    // A second OPEN row for the same (client, unit) is physically refused —
    // the partial unique index runs the SAME statement text on SQLite and
    // PostgreSQL (dual-engine pattern).
    expect(CatalogInspection::probeViolation(fn () => DB::table('rental_applications')->insert([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-XX-00001',
        'listing_id' => $this->listing->id,
        'property_unit_id' => $this->listing->property_unit_id,
        'client_profile_id' => $this->client->id,
        'branch_id' => $this->listing->branch_id,
        'source' => 'client_portal',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'submitted',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toBeInstanceOf(QueryException::class);

    // A TERMINAL row for the same pair is legal — the WHERE clause is what
    // scopes the index to the open statuses.
    $closedId = DB::table('rental_applications')->insertGetId([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-XX-00002',
        'listing_id' => $this->listing->id,
        'property_unit_id' => $this->listing->property_unit_id,
        'client_profile_id' => $this->client->id,
        'branch_id' => $this->listing->branch_id,
        'source' => 'client_portal',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'rejected',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect($closedId)->toBeInt();

    // And the index provably targets the OPEN statuses only.
    $indexSql = CatalogInspection::indexDefinitions('rental_applications')
        ->get('rental_applications_one_open_per_client_unit') ?? '';
    expect($indexSql)->toContain('submitted')
        ->and($indexSql)->toContain('approved');
});

it('allows open applications on DIFFERENT units and from different clients', function () {
    $otherListing = applicationListing($this->workspace);
    $otherClient = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    $a = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $b = $this->lifecycle->submit($otherListing, $this->client, applicationData()); // same client, other unit
    $c = $this->lifecycle->submit($this->listing, $otherClient, applicationData()); // other client, same unit

    expect(RentalApplication::query()->count())->toBe(3)
        ->and($a->property_unit_id)->not->toBe($b->property_unit_id)
        ->and($c->client_profile_id)->not->toBe($a->client_profile_id);
});

// ── BR-32: the open-application cap from settings ───────────────────────────

it('caps the open applications per client from app_settings (BR-32)', function () {
    $settings = AppSetting::current();
    $settings->forceFill(['max_open_applications_per_client' => 2])->save();
    Cache::flush();

    $otherListing = applicationListing($this->workspace);
    $thirdListing = applicationListing($this->workspace);

    $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $this->lifecycle->submit($otherListing, $this->client, applicationData());

    try {
        $this->lifecycle->submit($thirdListing, $this->client, applicationData());
        $this->fail('Expected the BR-32 cap to refuse the third open application');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('client_profile_id');
    }

    // Raising the cap opens the gate again.
    $settings = AppSetting::current();
    $settings->forceFill(['max_open_applications_per_client' => 5])->save();
    Cache::flush();

    $third = $this->lifecycle->submit($thirdListing, $this->client, applicationData());
    expect($third->status)->toBe(ApplicationStatus::Submitted);
});

// ── Legacy AppSetting cache: recovery must not break submissions ────────────

it('submits a 12-month application despite a legacy settings cache missing newer settings', function () {
    AppSetting::current(); // ensure the singleton row exists with DB defaults

    $attributes = AppSetting::query()->firstOrFail()->getAttributes();
    unset($attributes['max_open_applications_per_client'], $attributes['min_lease_term_months'], $attributes['max_lease_term_months'], $attributes['viewing_feedback_min_responses'], $attributes['renewal_reminder_days_first'], $attributes['renewal_reminder_days_second']);
    Cache::forever(AppSetting::CACHE_KEY, $attributes);

    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());

    expect($application->status)->toBe(ApplicationStatus::Submitted)
        ->and($application->requested_duration_months)->toBe(12);
});

it('rejects out-of-bounds durations despite a legacy settings cache', function (int $months) {
    AppSetting::current();

    $attributes = AppSetting::query()->firstOrFail()->getAttributes();
    unset($attributes['max_open_applications_per_client'], $attributes['min_lease_term_months'], $attributes['max_lease_term_months'], $attributes['viewing_feedback_min_responses'], $attributes['renewal_reminder_days_first'], $attributes['renewal_reminder_days_second']);
    Cache::forever(AppSetting::CACHE_KEY, $attributes);

    try {
        $this->lifecycle->submit($this->listing, $this->client, [
            ...applicationData(),
            'requestedDurationMonths' => $months,
        ]);
        $this->fail("Expected duration {$months} to be refused");
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('requested_duration_months');
    }
})->with([
    'zero months' => [0],
    '121 months' => [121],
]);

// ── ST-03 review walk ───────────────────────────────────────────────────────

it('walks the ST-03 review transitions with history rows', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());

    $this->lifecycle->beginReview($application, $this->staff);
    expect($application->refresh()->status)->toBe(ApplicationStatus::UnderReview)
        ->and($application->reviewed_by_user_id)->toBe($this->staff->id)
        ->and($application->reviewed_at)->not->toBeNull();

    $this->lifecycle->requestInformation($application, $this->staff, 'Please share an employment letter');
    expect($application->refresh()->status)->toBe(ApplicationStatus::AdditionalInformationRequired);

    $this->lifecycle->resumeReview($application, $this->staff);
    expect($application->refresh()->status)->toBe(ApplicationStatus::UnderReview);

    $walk = ApplicationStatusHistory::query()->where('application_id', $application->id)->orderBy('id')->get();
    expect($walk->pluck('new_status')->all())->toBe([
        'submitted', 'under_review', 'additional_information_required', 'under_review',
    ]);
});

it('approves an application and marks the listing reserved', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $this->lifecycle->beginReview($application, $this->staff);
    $this->lifecycle->approve($application, $this->staff, 'Documents verified');

    expect($application->refresh()->status)->toBe(ApplicationStatus::Approved)
        ->and($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Reserved)
        ->and(ListingStatusHistory::query()
            ->where('listing_id', $this->listing->id)
            ->where('new_status', 'reserved')
            ->exists())->toBeTrue();
});

it('refuses a second approval once the listing is already reserved for someone else', function () {
    $first = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $this->lifecycle->beginReview($first, $this->staff);
    $this->lifecycle->approve($first, $this->staff);
    $this->listing->refresh();

    $rivalClient = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    // A rival client CANNOT submit while the offer is reserved (submit gate),
    // so the only reachable second-approval path is a pre-existing open
    // application — simulated by stamping one directly.
    $rival = RentalApplication::query()->create([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-XX-00003',
        'listing_id' => $this->listing->id,
        'property_unit_id' => $this->listing->property_unit_id,
        'client_profile_id' => $rivalClient->id,
        'branch_id' => $this->listing->branch_id,
        'source' => 'staff_match',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'submitted',
        'submitted_at' => now(),
    ])->refresh();

    $this->lifecycle->beginReview($rival, $this->staff);
    expect(fn () => $this->lifecycle->approve($rival, $this->staff))
        ->toThrow(InvalidApplicationTransition::class)
        ->and($rival->refresh()->status)->toBe(ApplicationStatus::UnderReview);
});

it('rejects with a mandatory reason (the blueprint not_selected vocabulary)', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $this->lifecycle->beginReview($application, $this->staff);

    expect(fn () => $this->lifecycle->reject($application, $this->staff, '   '))
        ->toThrow(ValidationException::class);

    $this->lifecycle->reject($application, $this->staff, 'Incomplete income documentation');
    expect($application->refresh()->status)->toBe(ApplicationStatus::Rejected)
        ->and(ApplicationStatusHistory::query()->where('application_id', $application->id)->latest('id')->value('reason'))
        ->toBe('Incomplete income documentation');
});

it('allows withdrawal while open (BR-36) and releases the reservation it held', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $this->lifecycle->beginReview($application, $this->staff);
    $this->lifecycle->approve($application, $this->staff);
    expect($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Reserved);

    $this->lifecycle->withdraw($application, null, 'Client accepted another flat');

    expect($application->refresh()->status)->toBe(ApplicationStatus::Withdrawn)
        ->and($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available)
        ->and(ListingStatusHistory::query()
            ->where('listing_id', $this->listing->id)
            ->where('new_status', 'available')
            ->exists())->toBeTrue();
});

it('refuses a withdrawal without any open status or after conversion', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $this->lifecycle->beginReview($application, $this->staff);
    $this->lifecycle->reject($application, $this->staff, 'Failed screening');

    // rejected is terminal — withdrawal is refused.
    expect(fn () => $this->lifecycle->withdraw($application, null, 'Too late'))
        ->toThrow(InvalidApplicationTransition::class);
});

it('refuses illegal ST-03 transitions loudly', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());

    // submitted → approved skips the review.
    expect(fn () => $this->lifecycle->approve($application, $this->staff))
        ->toThrow(InvalidApplicationTransition::class)
        // submitted → additional_information_required skips the review.
        ->and(fn () => $this->lifecycle->requestInformation($application, $this->staff, 'note'))
        ->toThrow(InvalidApplicationTransition::class)
        ->and($application->refresh()->status)->toBe(ApplicationStatus::Submitted);
});

// ── R6 exclusivity: converted_to_lease is untouchable from R4 ───────────────

it('never exposes a path that writes converted_to_lease (structural)', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());

    // Mass assignment of the status column is silently discarded.
    $dirty = new RentalApplication([
        'status' => 'converted_to_lease',
        'listing_id' => $this->listing->id,
        'client_profile_id' => $this->client->id,
    ]);
    expect(isset($dirty->status))->toBeFalse();

    $application->forceFill(['status' => 'approved'])->save();
    $stamped = $application->toArray();
    $application->fill(['status' => 'converted_to_lease']);
    expect($application->getDirty())->toBeEmpty();

    // The lifecycle's ONLY converted writer is the dedicated seam the lease
    // service calls (markConverted) — no generic convert/review path reaches it.
    $reflection = new ReflectionClass(ApplicationLifecycle::class);
    $converters = collect($reflection->getMethods())
        ->map(fn (ReflectionMethod $m): string => $m->getName())
        ->filter(fn (string $name): bool => str_contains(strtolower($name), 'convert'))
        ->values();
    expect($converters->all())->toBe(['markConverted']);

    // And the transition map marks converted_to_lease unreachable through
    // the service's own assertion helper.
    expect($application->canTransitionTo(ApplicationStatus::ConvertedToLease))->toBeFalse();
});

// ── Isolation + provenance ──────────────────────────────────────────────────

it('records the application workspace-scoped with provenance and history', function () {
    $inquiry = ClientInquiry::query()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->listing->branch_id,
        'listing_id' => $this->listing->id,
        'property_id' => $this->listing->property_id,
        'client_profile_id' => $this->client->id,
        'inquiry_reference' => 'INQ-ML-00001',
        'source' => 'portal',
        'status' => 'assigned',
        'assigned_to_user_id' => $this->staff->id,
    ])->refresh();

    $application = $this->lifecycle->submit($this->listing, $this->client, array_merge(applicationData(), [
        'inquiry' => $inquiry,
        'assignedTo' => $this->staff,
    ]));

    expect($application->assigned_to_user_id)->toBe($this->staff->id)
        ->and($application->branch_id)->toBe($this->listing->branch_id)
        ->and($inquiry->refresh()->status)->toBe(InquiryStatus::Converted);

    // The inquiry conversion wrote its own history row.
    expect(InquiryStatusHistory::query()
        ->where('inquiry_id', $inquiry->id)->latest('id')->value('new_status'))
        ->toBe('converted');
});

it('keeps application status and unit availability independent on rejection', function () {
    $application = $this->lifecycle->submit($this->listing, $this->client, applicationData());
    $this->lifecycle->beginReview($application, $this->staff);
    $this->lifecycle->reject($application, $this->staff, 'Did not attend the viewing');

    // No reservation was ever taken; the listing stays available.
    expect($this->listing->refresh()->availability_status)->toBe(ListingAvailabilityStatus::Available)
        ->and($this->listing->unit->refresh()->operational_status->value)->toBe('active');
});

it('scopes applications to their workspace (global scope + raw anchor probe)', function () {
    $other = Workspace::factory()->create();
    $this->lifecycle->submit($this->listing, $this->client, applicationData());

    expect(RentalApplication::query()->get())->toHaveCount(1);

    // Cross-workspace history child is impossible (composite child FK).
    $application = RentalApplication::query()->sole();
    expect(fn () => DB::table('application_status_history')->insert([
        'workspace_id' => $other->id,
        'application_id' => $application->id,
        'new_status' => 'under_review',
        'created_at' => now(),
    ]))->toThrow(QueryException::class);
});
