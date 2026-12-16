<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Enums\LeasePartyRole;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseParty;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase R6 — lease parties (FINAL-INTEGRATED-SCHEMA §2.7.3): additional
 * contractual parties (co-tenants, guarantors, co-owners) beside the
 * principal pair that lives on the lease row. EXACTLY ONE of the two
 * profile FKs is set — app rule + CHECK constraint (both engines).
 */
beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->branch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $this->staff = User::factory()->create();

    $property = Property::factory()->inWorkspace($this->workspace)->createOne(['branch_id' => $this->branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $this->listing = PropertyListing::factory()->forUnit($unit)->published()->createOne();
    $this->ownerProfile = $this->listing->ownerProfile;
    $this->client = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    $this->lease = Lease::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_reference' => 'LSE-ML-00001',
        'property_id' => $this->listing->property_id,
        'property_unit_id' => $this->listing->property_unit_id,
        'owner_profile_id' => $this->ownerProfile->id,
        'client_profile_id' => $this->client->id,
        'branch_id' => $this->branch->id,
        'executing_staff_user_id' => $this->staff->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addYear()->toDateString(),
        'duration_months' => 12,
        'monthly_rent' => '15000.00',
        'currency_code' => 'MVR',
        'payment_frequency' => 'monthly',
        'status' => 'draft',
    ]);
});

it('records a guarantor with exactly one profile link', function () {
    $guarantorClient = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    $party = LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'client_profile_id' => $guarantorClient->id,
        'party_role' => 'guarantor',
    ]);

    expect($party->party_role)->toBe(LeasePartyRole::Guarantor)
        ->and($party->client_profile_id)->toBe($guarantorClient->id)
        ->and($party->owner_profile_id)->toBeNull()
        ->and($this->lease->parties()->count())->toBe(1);
});

it('records a co-owner party on the owner side', function () {
    $coOwner = OwnerProfile::factory()->active()->inWorkspace($this->workspace)->createOne();

    $party = LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'owner_profile_id' => $coOwner->id,
        'party_role' => 'co_owner',
    ]);

    expect($party->owner_profile_id)->toBe($coOwner->id)
        ->and($party->client_profile_id)->toBeNull();
});

it('refuses a party with BOTH profiles set (model + CHECK)', function () {
    expect(fn () => LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'client_profile_id' => $this->client->id,
        'party_role' => 'co_tenant',
    ]))->toThrow(ValidationException::class);

    // The CHECK constraint holds at the engine level too (raw insert,
    // identical SQL on SQLite and PostgreSQL).
    expect(fn () => DB::table('lease_parties')->insert([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'client_profile_id' => $this->client->id,
        'party_role' => 'co_tenant',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('refuses a party with NEITHER profile set (model + CHECK)', function () {
    expect(fn () => LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'party_role' => 'co_tenant',
    ]))->toThrow(ValidationException::class);

    expect(fn () => DB::table('lease_parties')->insert([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'party_role' => 'co_tenant',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('keeps parties workspace-safe and lease-bound (composite FKs)', function () {
    $other = Workspace::factory()->create();
    $coTenant = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);

    // A party of another workspace cannot attach to this lease.
    expect(fn () => DB::table('lease_parties')->insert([
        'workspace_id' => $other->id,
        'lease_id' => $this->lease->id,
        'client_profile_id' => $coTenant->id,
        'party_role' => 'co_tenant',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // A lease row is RESTRICTed while parties reference it.
    $party = LeaseParty::query()->create([
        'workspace_id' => $this->workspace->id,
        'lease_id' => $this->lease->id,
        'client_profile_id' => $coTenant->id,
        'party_role' => 'co_tenant',
    ]);

    expect(fn () => $this->lease->delete())->toThrow(QueryException::class)
        ->and(LeaseParty::query()->find($party->id))->not->toBeNull();
});
