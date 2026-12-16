<?php

declare(strict_types=1);

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\LeaseDemoSeeder;

use function Pest\Laravel\seed;

/**
 * Phase R6 — the LeaseDemoSeeder dataset contract (roadmap §R6/§5): the
 * Malé application advances through the REAL lease walk — approved lease,
 * document v1, dual signatures, ACTIVE — and the unit's offer ends `rented`.
 */
beforeEach(function () {
    config(['workspaces.default_workspace_slug' => 'default']);

    $this->seed([
        RoleAndPermissionSeeder::class,
        WorkspaceSeeder::class,
        UserSeeder::class,
        ModuleSeeder::class,
        GeographySeeder::class,
        BranchSeeder::class,
        BranchServiceAreaSeeder::class,
        PropertyTypeSeeder::class,
        ProfileDemoSeeder::class,
        PropertyDemoSeeder::class,
        ListingDemoSeeder::class,
        AcquisitionDemoSeeder::class,
    ]);
});

function leaseDemoWorkspace(): Workspace
{
    return Workspace::query()->where('slug', (string) config('workspaces.default_workspace_slug', 'default'))->sole();
}

it('seeds one active lease with a document and dual signatures', function () {
    seed(LeaseDemoSeeder::class);

    $workspace = leaseDemoWorkspace();
    $leases = Lease::query()->where('workspace_id', $workspace->id)->get();

    expect($leases)->toHaveCount(1);

    $lease = $leases->sole();
    expect($lease->status)->toBe(LeaseStatus::Active)
        ->and($lease->activated_at)->not->toBeNull()
        ->and($lease->fully_signed_at)->not->toBeNull()
        ->and($lease->lease_reference)->toMatch('/^LSE-ML-\d{5}$/')
        ->and($lease->application_id)->not->toBeNull()
        ->and((float) $lease->monthly_rent)->toBe(12500.0) // the Malé offer's rent
        ->and($lease->duration_months)->toBe(12)
        ->and((float) $lease->security_deposit_amount)->toBeGreaterThan(0);

    // The document chain: exactly v1, final, hashed, with a stored file.
    $documents = LeaseDocument::query()->where('lease_id', $lease->id)->get();
    expect($documents)->toHaveCount(1)
        ->and($documents->sole()->document_version)->toBe(1)
        ->and($documents->sole()->is_final)->toBeTrue()
        ->and($documents->sole()->document_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($documents->sole()->fileItem)->not->toBeNull();

    // Dual signatures on the same final version.
    $signatures = LeaseSignature::query()->where('lease_id', $lease->id)->get();
    expect($signatures)->toHaveCount(2)
        ->and($signatures->pluck('signer_role')->all())->toBe(['owner', 'client'])
        ->and($signatures->every(fn (LeaseSignature $s) => $s->status->value === 'signed'))->toBeTrue()
        ->and($signatures->pluck('document_hash_at_signing')->unique())->toHaveCount(1);

    // The application is converted; the offer is rented.
    expect(RentalApplication::query()->whereKey($lease->application_id)->sole()->status)
        ->toBe(ApplicationStatus::ConvertedToLease);

    $unitListing = PropertyListing::query()
        ->where('workspace_id', $workspace->id)
        ->where('property_unit_id', $lease->property_unit_id)
        ->sole();
    expect($unitListing->availability_status)->toBe(ListingAvailabilityStatus::Rented);

    // The OTHER (Hulhumalé) offer keeps its reserved state from R3. The
    // integrated dataset holds TWO Hulhumalé offers — the R3 slice's
    // reserved unit A-1 and the acquisition slice's published unit B-1 —
    // so target the reserved one by its own title.
    $other = PropertyListing::query()
        ->where('workspace_id', $workspace->id)
        ->where('title', '2-bedroom apartment in Lotus Court, Hulhumalé')
        ->sole();
    expect($other->availability_status)->toBe(ListingAvailabilityStatus::Reserved);
});

it('is idempotent on re-seed', function () {
    seed(LeaseDemoSeeder::class);
    $workspace = leaseDemoWorkspace();
    $count = Lease::query()->where('workspace_id', $workspace->id)->count();

    expect($count)->toBe(1);

    seed(LeaseDemoSeeder::class);

    expect(Lease::query()->where('workspace_id', $workspace->id)->count())->toBe($count);
});

it('guards its prerequisites and skips instead of throwing', function () {
    $workspace = Workspace::factory()->create(['slug' => 'lease-prereq']);
    config(['workspaces.default_workspace_slug' => 'lease-prereq']);

    seed(LeaseDemoSeeder::class);

    expect(Lease::query()->where('workspace_id', $workspace->id)->count())->toBe(0);
});
