<?php

declare(strict_types=1);

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * Phase R6 — BR-54: at most ONE LIVE lease per unit (status in
 * awaiting_signatures / partially_signed / active). The partial unique
 * index runs the SAME statement text on SQLite and PostgreSQL (dual-engine
 * pattern); the lifecycle adds the friendly 422 on top, and a draft or a
 * terminal lease never conflicts.
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->staff = User::factory()->create();
    $this->manager = User::factory()->create();

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $this->unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($this->unit)->published()->createOne();
});

function liveLeaseRow(Workspace $workspace, PropertyListing $listing, string $reference, string $status = 'active'): int
{
    return DB::table('leases')->insertGetId([
        'workspace_id' => $workspace->id,
        'lease_reference' => $reference,
        'application_id' => null,
        'property_id' => $listing->property_id,
        'property_unit_id' => $listing->property_unit_id,
        'owner_profile_id' => $listing->owner_profile_id,
        'client_profile_id' => ClientProfile::factory()->active()->inWorkspace($workspace)->createOne(['phone_verified_at' => now()])->id,
        'branch_id' => $listing->branch_id,
        'executing_staff_user_id' => User::factory()->create()->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addYear()->toDateString(),
        'duration_months' => 12,
        'monthly_rent' => '15000.00',
        'advance_amount' => '0.00',
        'security_deposit_amount' => '0.00',
        'currency_code' => 'MVR',
        'payment_frequency' => 'monthly',
        'status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('proves the BR-54 partial unique index on raw inserts (dual-engine statement)', function () {
    liveLeaseRow($this->workspace, $this->listing, 'LSE-ML-00001', 'active');

    // A second LIVE lease on the same unit is physically refused.
    expect(CatalogInspection::probeViolation(fn () => liveLeaseRow($this->workspace, $this->listing, 'LSE-ML-00002', 'awaiting_signatures')))
        ->toBeInstanceOf(QueryException::class);

    // The index provably targets the live statuses only.
    $indexSql = CatalogInspection::indexDefinitions('leases')
        ->get('leases_one_live_per_unit') ?? '';
    expect($indexSql)->toContain('awaiting_signatures')
        ->and($indexSql)->toContain('partially_signed')
        ->and($indexSql)->toContain('active');
});

it('allows drafts and terminal leases beside a live one (BR-54 scope)', function () {
    liveLeaseRow($this->workspace, $this->listing, 'LSE-ML-00001', 'active');

    // A draft never conflicts (it is not live yet).
    $draftId = liveLeaseRow($this->workspace, $this->listing, 'LSE-ML-00002', 'draft');
    expect($draftId)->toBeInt();

    // A terminated lease beside an active one is normal history.
    $terminatedId = liveLeaseRow($this->workspace, $this->listing, 'LSE-ML-00003', 'terminated');
    expect($terminatedId)->toBeInt();

    // The same lease content on ANOTHER unit is untouched.
    $otherListing = PropertyListing::factory()->published()->createOne(['workspace_id' => $this->workspace->id]);
    expect(liveLeaseRow($this->workspace, $otherListing, 'LSE-ML-00004', 'active'))->toBeInt();
});

it('converts the index violation into the friendly 422 at the lifecycle boundary', function () {
    // A live lease already sits on the unit; a second one moving into
    // awaiting_signatures is refused with a friendly validation error.
    // (The reference deliberately sits OUTSIDE the allocator's window —
    // the sequence starts at 00001 and this fixture must not collide
    // with the draft's own reference.)
    liveLeaseRow($this->workspace, $this->listing, 'LSE-ML-90001', 'active');

    $client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    $application = RentalApplication::query()->make([])->forceFill([
        'workspace_id' => $this->workspace->id,
        'application_reference' => 'APP-BR54-0001',
        'listing_id' => $this->listing->id,
        'property_unit_id' => $this->unit->id,
        'client_profile_id' => $client->id,
        'branch_id' => $this->branch->id,
        'source' => 'client_portal',
        'requested_start_date' => now()->addDays(5)->toDateString(),
        'requested_duration_months' => 12,
        'currency_code' => 'MVR',
        'status' => 'approved',
        'submitted_at' => now(),
    ]);
    $application->save();

    $lifecycle = app(LeaseLifecycle::class);
    $lease = $lifecycle->draftFromApplication($application, $this->staff, [
        'startDate' => now()->addDays(5)->toDateString(),
        'durationMonths' => 12,
        'monthlyRent' => '15000.00',
    ]);
    $lifecycle->approve($lease, $this->manager);

    try {
        $lifecycle->sendForSignatures($lease->refresh(), $this->staff);
        $this->fail('Expected BR-54 to refuse the second live lease');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('property_unit_id')
            ->and(reset($exception->errors()['property_unit_id']))->toContain('one live lease');
    }

    expect($lease->refresh()->status)->toBe(LeaseStatus::Draft)
        ->and(Lease::query()->withoutGlobalScope('workspace')->where('status', 'active')->count())->toBe(1);
});
