<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Exceptions\InvalidRegistrationTransition;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Models\PropertyRegistrationHistory;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Services\PropertyLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase R2 — the property-registration lifecycle (ST-01, BR-14, the approval
 * transaction). The registration is the owner's submission — never directly
 * a rentable record; approval is the single conversion point into
 * property + unit + ownership, executed atomically with history.
 */
beforeEach(function () {
    $this->seed(ModuleSeeder::class);

    $this->workspace = Workspace::factory()->create();
    $this->staff = User::factory()->create();
    $this->island = Island::factory()->create(['name' => 'Malé']);
    $this->branch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Malé Branch',
        'slug' => 'male', // config/properties.php: male → ML (H4R-ML-… codes)
        'is_active' => true,
    ]);
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'island_id' => $this->island->id,
    ]);
    $this->type = PropertyType::factory()->create(['code' => 'apartment']);

    $this->ownerUser = User::factory()->create();
    $this->ownerProfile = OwnerProfile::factory()->active()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->ownerUser->id,
        'phone' => '+960 7781234',
        'phone_verified_at' => now(),
    ]);

    $this->lifecycle = app(PropertyLifecycle::class);
});

/**
 * A valid draft registration owned by the active demo owner.
 */
function draftRegistration(): PropertyRegistration
{
    $test = test();

    return PropertyRegistration::factory()->create([
        'workspace_id' => $test->workspace->id,
        'owner_profile_id' => $test->ownerProfile->id,
        'property_type_id' => $test->type->id,
        'island_id' => $test->island->id,
        'status' => 'draft',
    ]);
}

// ── ST-01 legal transitions ─────────────────────────────────────────────────

it('submits a draft: draft → submitted with derived branch and history (BR-20)', function () {
    $registration = draftRegistration();

    $this->lifecycle->submit($registration, actor: $this->ownerUser);

    expect($registration->refresh()->status->value)->toBe('submitted')
        ->and($registration->submitted_at)->not->toBeNull()
        // Branch derived from coverage, staff-adjustable (BR-20).
        ->and($registration->branch_id)->toBe($this->branch->id)
        ->and(PropertyRegistrationHistory::query()->where('registration_id', $registration->id)->count())->toBe(1);
});

it('moves submitted → under_review when a specialist takes it', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);

    $this->lifecycle->review($registration, actor: $this->staff);

    expect($registration->refresh()->status->value)->toBe('under_review')
        ->and($registration->assigned_to_user_id)->toBe($this->staff->id)
        ->and($registration->reviewed_by_user_id)->toBeNull();
});

it('approves: under_review → approved creates property + unit + ownership atomically', function () {
    $registration = draftRegistration();
    $registration->forceFill(['proposed_name' => 'Huntheri Flat', 'room_count' => 2, 'bathroom_count' => 1.5])->save();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);

    $property = $this->lifecycle->approve($registration, actor: $this->staff);

    $registration->refresh();

    // One property, correctly coded and branch-owned.
    expect($registration->status->value)->toBe('approved')
        ->and($registration->approved_property_id)->toBe($property->id)
        ->and($property->workspace_id)->toBe($this->workspace->id)
        ->and($property->branch_id)->toBe($this->branch->id)
        ->and($property->property_code)->toMatch('/^H4R-ML-\d{5}$/')
        ->and($property->name)->toBe('Huntheri Flat')
        ->and($property->island_id)->toBe($this->island->id)
        ->and($property->created_by_user_id)->toBe($this->staff->id);

    // The first unit carries the registered attributes.
    $unit = PropertyUnit::query()->where('property_id', $property->id)->sole();
    expect($unit->unit_code)->toBe('A-1')
        ->and($unit->bedrooms)->toBe(2)
        ->and((float) $unit->bathrooms)->toBe(1.5)
        ->and($unit->workspace_id)->toBe($this->workspace->id);

    // Ownership recorded from the approval date (valid_until NULL = current).
    $ownership = PropertyOwnership::query()->where('property_id', $property->id)->sole();
    expect($ownership->owner_profile_id)->toBe($this->ownerProfile->id)
        ->and((float) $ownership->ownership_percentage)->toBe(100.0)
        ->and($ownership->valid_from->toDateString())->toBe(now()->toDateString())
        ->and($ownership->valid_until)->toBeNull()
        ->and($ownership->recorded_by_user_id)->toBe($this->staff->id);

    // History preserves the whole walk: submitted, under_review, approved.
    $statuses = PropertyRegistrationHistory::query()
        ->where('registration_id', $registration->id)
        ->orderBy('id')
        ->pluck('new_status');
    expect($statuses->all())->toBe(['submitted', 'under_review', 'approved']);
});

it('rejects with a mandatory reason: under_review → rejected', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);

    $this->lifecycle->reject($registration, actor: $this->staff, reason: 'Ownership deed missing');

    expect($registration->refresh()->status->value)->toBe('rejected')
        ->and($registration->rejection_reason)->toBe('Ownership deed missing')
        ->and($registration->reviewed_by_user_id)->toBe($this->staff->id)
        ->and($registration->reviewed_at)->not->toBeNull()
        ->and(Property::query()->count())->toBe(0);
});

it('refuses to reject without a reason', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);

    $this->lifecycle->reject($registration, actor: $this->staff, reason: '   ');
})->throws(ValidationException::class);

it('requests changes and lets the owner resubmit: under_review → changes_requested → submitted', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);

    $this->lifecycle->requestChanges($registration, actor: $this->staff, remarks: 'Add the goalhi name');

    expect($registration->refresh()->status->value)->toBe('changes_requested')
        ->and($registration->reviewed_by_user_id)->toBe($this->staff->id);

    $this->lifecycle->submit($registration, actor: $this->ownerUser);

    expect($registration->refresh()->status->value)->toBe('submitted')
        ->and(PropertyRegistrationHistory::query()->where('registration_id', $registration->id)->count())->toBe(4);
});

it('withdraws from draft, submitted, under_review and changes_requested', function () {
    foreach (['draft', 'submitted', 'under_review', 'changes_requested'] as $state) {
        $registration = draftRegistration();
        if ($state === 'submitted') {
            $this->lifecycle->submit($registration, actor: $this->ownerUser);
        }
        if (in_array($state, ['under_review', 'changes_requested'], true)) {
            $this->lifecycle->submit($registration, actor: $this->ownerUser);
            $this->lifecycle->review($registration, actor: $this->staff);
        }
        if ($state === 'changes_requested') {
            $this->lifecycle->requestChanges($registration, actor: $this->staff, remarks: '…');
        }

        $this->lifecycle->withdraw($registration, actor: $this->ownerUser);

        expect($registration->refresh()->status->value)->toBe('withdrawn');
    }
});

// ── ST-01 illegal transitions ───────────────────────────────────────────────

it('forbids every non-ST-01 transition (draft cannot approve/review, terminal states are terminal)', function () {
    $actions = [
        'submit' => fn (PropertyRegistration $r, User $actor) => $this->lifecycle->submit($r, actor: $actor),
        'review' => fn (PropertyRegistration $r, User $actor) => $this->lifecycle->review($r, actor: $actor),
        'approve' => fn (PropertyRegistration $r, User $actor) => $this->lifecycle->approve($r, actor: $actor),
        'reject' => fn (PropertyRegistration $r, User $actor) => $this->lifecycle->reject($r, actor: $actor, reason: 'x'),
        'requestChanges' => fn (PropertyRegistration $r, User $actor) => $this->lifecycle->requestChanges($r, actor: $actor, remarks: 'x'),
        'withdraw' => fn (PropertyRegistration $r, User $actor) => $this->lifecycle->withdraw($r, actor: $actor),
    ];

    // draft → anything but submit/withdraw is illegal.
    $draft = draftRegistration();
    foreach (['review', 'approve', 'reject', 'requestChanges'] as $action) {
        expect(fn () => $actions[$action]($draft, $this->staff))->toThrow(InvalidRegistrationTransition::class);
    }

    // submitted → approved / rejected / changes_requested (must be reviewed first).
    $submitted = draftRegistration();
    $this->lifecycle->submit($submitted, actor: $this->ownerUser);
    foreach (['approve', 'reject', 'requestChanges'] as $action) {
        expect(fn () => $actions[$action]($submitted, $this->staff))->toThrow(InvalidRegistrationTransition::class);
    }

    // Terminal states: approved / rejected / withdrawn accept nothing.
    $approved = draftRegistration();
    $this->lifecycle->submit($approved, actor: $this->ownerUser);
    $this->lifecycle->review($approved, actor: $this->staff);
    $this->lifecycle->approve($approved, actor: $this->staff);
    foreach (array_keys($actions) as $action) {
        expect(fn () => $actions[$action]($approved, $this->staff))->toThrow(InvalidRegistrationTransition::class);
    }

    $rejected = draftRegistration();
    $this->lifecycle->submit($rejected, actor: $this->ownerUser);
    $this->lifecycle->review($rejected, actor: $this->staff);
    $this->lifecycle->reject($rejected, actor: $this->staff, reason: 'no');
    foreach (array_keys($actions) as $action) {
        expect(fn () => $actions[$action]($rejected, $this->ownerUser))->toThrow(InvalidRegistrationTransition::class);
    }

    $withdrawn = draftRegistration();
    $this->lifecycle->withdraw($withdrawn, actor: $this->ownerUser);
    foreach (array_keys($actions) as $action) {
        expect(fn () => $actions[$action]($withdrawn, $this->ownerUser))->toThrow(InvalidRegistrationTransition::class);
    }
});

it('blocks a duplicate conversion: a registration can only ever approve once', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);
    $this->lifecycle->approve($registration, actor: $this->staff);

    // The approved registration is terminal — a second approval attempt is
    // an illegal transition, so the UNIQUE(approved_property_id) backstop is
    // never even reached.
    expect(fn () => $this->lifecycle->approve($registration, actor: $this->staff))
        ->toThrow(InvalidRegistrationTransition::class)
        ->and(Property::query()->count())->toBe(1);

    // And the schema itself makes one-conversion-per-registration impossible
    // to bypass: approved_property_id is UNIQUE — two registrations can never
    // point at the same property (raw-insert proof).
    $other = draftRegistration();
    expect(fn () => DB::table('property_registrations')->insert([
        'workspace_id' => $other->workspace_id,
        'owner_profile_id' => $other->owner_profile_id,
        'property_type_id' => $other->property_type_id,
        'island_id' => $other->island_id,
        'room_count' => 1,
        'furnished_status' => 'unfurnished',
        'target_monthly_rent' => 10000,
        'currency_code' => 'MVR',
        'status' => 'approved',
        'approved_property_id' => $registration->approved_property_id,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('rolls the whole approval back when the property insert fails mid-transaction (atomicity)', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);

    // Sabotage: occupy the very property code the allocator will hand out
    // next (value 1 → H4R-ML-00001). The properties INSERT then fails on
    // UNIQUE(workspace_id, property_code) INSIDE the approval transaction —
    // everything must roll back: registration status, the burned sequence
    // value, and any unit/ownership/history rows written before the failure.
    Property::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'created_by_user_id' => $this->staff->id,
        'property_code' => 'H4R-ML-00001',
    ]);

    try {
        $this->lifecycle->approve($registration, actor: $this->staff);
        $this->fail('Approval should have failed on the duplicate code');
    } catch (QueryException) {
        // expected
    }

    expect($registration->refresh()->status->value)->toBe('under_review')
        ->and(Property::query()->count())->toBe(1)
        ->and(PropertyUnit::query()->count())->toBe(0)
        ->and(PropertyOwnership::query()->count())->toBe(0)
        ->and(PropertyRegistrationHistory::query()->where('registration_id', $registration->id)->count())->toBe(2);
});

// ── BR-14 phone-verified gate ───────────────────────────────────────────────

it('refuses submission when the owner profile has no verified phone (BR-14)', function () {
    $registration = draftRegistration();
    $this->ownerProfile->forceFill(['phone_verified_at' => null])->save();

    $this->lifecycle->submit($registration, actor: $this->ownerUser);
})->throws(InvalidRegistrationTransition::class);

it('refuses submission when the owner profile is not active (BR-14)', function () {
    foreach (['pending', 'suspended'] as $status) {
        $registration = draftRegistration();
        $this->ownerProfile->forceFill(['status' => $status])->save();

        try {
            $this->lifecycle->submit($registration, actor: $this->ownerUser);
            $this->fail("Submission should be blocked for status {$status}");
        } catch (InvalidRegistrationTransition) {
            expect($registration->refresh()->status->value)->toBe('draft');
        }
    }
});

it('refuses submission when the owner profile is soft-deleted (AD-07)', function () {
    $registration = draftRegistration();
    $this->ownerProfile->delete();

    $this->lifecycle->submit($registration, actor: $this->ownerUser);
})->throws(InvalidRegistrationTransition::class);

it('re-checks BR-14 on resubmission from changes_requested', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);
    $this->lifecycle->requestChanges($registration, actor: $this->staff, remarks: '…');

    // Between the rounds the owner gets suspended — resubmission must fail.
    $this->ownerProfile->forceFill(['status' => 'suspended'])->save();

    $this->lifecycle->submit($registration, actor: $this->ownerUser);
})->throws(InvalidRegistrationTransition::class);

it('keeps the submitter identity in history rows', function () {
    $registration = draftRegistration();
    $this->lifecycle->submit($registration, actor: $this->ownerUser);
    $this->lifecycle->review($registration, actor: $this->staff);
    $this->lifecycle->reject($registration, actor: $this->staff, reason: 'duplicate');

    $rows = PropertyRegistrationHistory::query()
        ->where('registration_id', $registration->id)
        ->orderBy('id')
        ->get();

    expect($rows[0]->changed_by_user_id)->toBe($this->ownerUser->id)
        ->and($rows[1]->changed_by_user_id)->toBe($this->staff->id)
        ->and($rows[2]->remarks)->toBe('duplicate');
});
