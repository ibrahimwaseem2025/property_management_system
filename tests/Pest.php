<?php

use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Branches\Models\Branch;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Leases\Services\SignatureService;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Notifications\Services\MjmlCompiler;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceMembership;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        // RefreshDatabase rolls back the DB between tests but leaves the (array)
        // cache, so cached singletons like AppSetting::current() would leak a
        // stale model into the next test. Flush so each test starts clean.
        Cache::flush();

        // Multi-tenancy is row-level (a workspace_id column + the BelongsToWorkspace
        // global scope) — there are no per-tenant schemas/databases to create,
        // so creating a workspace is just a plain `workspaces`/`tenants` row in
        // the in-memory test DB. Nothing to strip here anymore.

        // MJML compilation shells out to `npx mjml` which takes ~600 ms per
        // template. 16 templates × every RefreshDatabase seed = painful.
        // Swap in a fake compiler for tests; real compilation is exercised
        // by the dedicated unit test that opts out of this binding.
        app()->bind(MjmlCompiler::class, fn () => new class extends MjmlCompiler
        {
            public function compile(string $mjml): string
            {
                return '<!doctype html><html><body>'.strip_tags($mjml).'</body></html>';
            }
        });
    })
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

/**
 * Create a workspace (`App\Domains\Workspaces\Models\Workspace` under the hood) for use in a test.
 * Tenancy is row-level, so this just writes a `workspaces` row — there are no
 * per-workspace schemas/databases to provision.
 */
function createWorkspace(string $slug = 'acme', ?string $name = null): Workspace
{
    return Workspace::create([
        'slug' => $slug,
        'name' => $name ?? ucfirst($slug),
        'status' => 'active',
    ]);
}

/**
 * Attach the user to a workspace (creating one on the fly when not supplied)
 * and grant them a workspace-scoped role. Defaults to `User` so most tests get
 * the standard file permissions; pass `null` to skip role assignment when a
 * bare membership is what the test needs.
 */
function joinWorkspace(User $user, ?Workspace $workspace = null, ?string $role = 'User'): Workspace
{
    $workspace ??= Workspace::query()->where('slug', 'acme')->first() ?? createWorkspace();

    if ($role === null) {
        $user->workspaces()->syncWithoutDetaching([$workspace->id]);
    } else {
        grantRoleOnWorkspace($user, $role, $workspace);
    }

    return $workspace;
}

/**
 * Build a workspace-scoped URL, e.g. `workspaceUrl($c, '/dashboard')` →
 * `/w/acme/dashboard`. Path is joined as-is; omit to get the root `/w/acme`.
 */
function workspaceUrl(Workspace $workspace, string $path = ''): string
{
    $path = $path === '' ? '' : '/'.ltrim($path, '/');

    return "/w/{$workspace->slug}{$path}";
}

/**
 * Assign a workspace-scoped role to a user on a specific workspace. Joins the
 * workspace first so the membership + role rows stay in sync. Resets the
 * PermissionRegistrar team id back to null so subsequent unscoped checks
 * (e.g. SuperAdmin) aren't accidentally constrained.
 */
function grantRoleOnWorkspace(User $user, string $role, Workspace $workspace): void
{
    WorkspaceMembership::attach($user, $workspace, $role);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
}

/**
 * Promote a user to platform SuperAdmin by setting the boolean column on the
 * users table. Independent of any workspace context; see `User::isSuperAdmin()`.
 */
function makeSuperAdmin(User $user): User
{
    $user->forceFill(['is_super_admin' => true])->save();

    return $user->refresh();
}

/**
 * Phase R7 finance fixture — an ACTIVE lease walked through the REAL
 * R4→R6 pipelines (application → review → approval → lease draft →
 * manager approval → document v1 → dual signatures → activation), with a
 * deterministic contract-PDF fake bound and deterministic money. The
 * activation transaction is the R7 seam: it has already created the
 * security-deposit container and the advance + monthly rent schedules.
 *
 * Overrides:
 *  - `startDate` (default '2026-01-15'), `durationMonths` (default 12),
 *    `monthlyRent` / `advanceAmount` / `securityDepositAmount`
 *    (default '15000.00').
 *
 * Returns workspace, branch, staff, manager, property, unit, listing,
 * client, lease, application — everything a finance suite needs.
 */
function financeActiveLease(array $overrides = []): array
{
    $monthlyRent = $overrides['monthlyRent'] ?? '15000.00';
    $advanceAmount = $overrides['advanceAmount'] ?? '15000.00';
    $securityDepositAmount = $overrides['securityDepositAmount'] ?? '15000.00';
    $durationMonths = $overrides['durationMonths'] ?? 12;
    // The R4 gate requires the requested start ≥ today, so the default is
    // the first day of NEXT month — every date a finance test needs is
    // derived from the lease's own rows, never hardcoded.
    $startDate = $overrides['startDate'] ?? now()->addMonthNoOverflow()->startOfMonth()->toDateString();

    $workspace = createWorkspace('finance-'.strtolower((string) Str::random(6)));
    $branch = Branch::factory()->createOne(['workspace_id' => $workspace->id, 'slug' => 'male', 'name' => 'Malé']);
    $staff = User::factory()->create();
    $manager = User::factory()->create();

    app()->bind(ContractPdfEngine::class, fn () => new class implements ContractPdfEngine
    {
        public function render(string $html, string $title): string
        {
            return 'PDF-BYTES::'.sha1($html).'::'.strlen($html);
        }
    });

    $property = Property::factory()->inWorkspace($workspace)->createOne(['branch_id' => $branch->id]);
    $unit = PropertyUnit::factory()->forProperty($property)->createOne();
    $listing = PropertyListing::factory()->forUnit($unit)->published()->createOne(['monthly_rent' => $monthlyRent]);
    $client = ClientProfile::factory()->active()->inWorkspace($workspace)->createOne(['phone_verified_at' => now()]);

    $applicationLifecycle = app(ApplicationLifecycle::class);
    $application = $applicationLifecycle->submit($listing, $client, [
        'source' => 'client_portal',
        'requestedStartDate' => $startDate,
        'requestedDurationMonths' => $durationMonths,
    ]);
    $applicationLifecycle->beginReview($application, $staff);
    $applicationLifecycle->approve($application, $staff);

    $lease = app(LeaseLifecycle::class)->draftFromApplication($application, $staff, [
        'startDate' => $startDate,
        'durationMonths' => $durationMonths,
        'monthlyRent' => $monthlyRent,
        'advanceAmount' => $advanceAmount,
        'securityDepositAmount' => $securityDepositAmount,
        'paymentFrequency' => 'monthly',
    ]);

    $leaseLifecycle = app(LeaseLifecycle::class);
    $leaseLifecycle->approve($lease, $manager);
    $leaseLifecycle->sendForSignatures($lease, $staff);

    $document = $lease->refresh()->documents()->orderByDesc('document_version')->first();
    $signatureService = app(SignatureService::class);
    foreach (['owner', 'client'] as $role) {
        $signature = $document->signatures()->where('signer_role', $role)->sole();
        $signatureService->sign($signature, $signature->signer, [
            'method' => 'typed_name',
            'typedName' => $signature->signer->fullName(),
        ]);
    }

    $leaseLifecycle->activate($lease->refresh(), $staff);

    // BR-76 machinery: the finance walk's staff/manager are branch staff
    // with the workspace roles the finance gates check (the seeder owns
    // the permission vocabulary).
    test()->seed(RoleAndPermissionSeeder::class);
    grantRoleOnWorkspace($staff, 'Staff', $workspace);
    grantRoleOnWorkspace($manager, 'Branch Manager', $workspace);
    $branch->users()->syncWithoutDetaching([$staff->id, $manager->id]);
    // Permission checks resolve against the workspace team from here on.
    app(PermissionRegistrar::class)->setPermissionsTeamId($workspace->id);

    $lease->refresh();
    $monthlySchedules = $lease->schedules()
        ->where('charge_kind', 'monthly_rent')
        ->orderBy('period_month')
        ->get();

    return [
        'workspace' => $workspace,
        'branch' => $branch,
        'staff' => $staff,
        'manager' => $manager,
        'property' => $property,
        'unit' => $unit,
        'listing' => $listing,
        'client' => $client,
        'application' => $application,
        'lease' => $lease,
        // Convenience anchors: the monthly rows in term order (index 0 =
        // month 1), and the advance row when the lease carries one.
        'monthlySchedules' => $monthlySchedules,
        'advanceSchedule' => $lease->schedules()->where('charge_kind', 'advance_rent')->first(),
    ];
}

/**
 * Phase R8 maintenance fixture — the R7 finance walk (a REAL active
 * lease on a REAL property) plus the property's 100% owner party, so the
 * BR-80 client/owner gates and the BR-81 branch derivation resolve
 * against live rows, never factory shortcuts.
 */
function maintenanceContext(): array
{
    $ctx = financeActiveLease();

    $ownerProfile = OwnerProfile::factory()->active()->inWorkspace($ctx['workspace'])->create();
    PropertyOwnership::factory()->create([
        'workspace_id' => $ctx['workspace']->id,
        'property_id' => $ctx['property']->id,
        'owner_profile_id' => $ownerProfile->id,
        'ownership_percentage' => 100,
        'recorded_by_user_id' => $ctx['staff']->id,
    ]);

    return array_merge($ctx, ['ownerProfile' => $ownerProfile]);
}

/**
 * A well-formed maintenance submission payload for the R8 suites.
 */
function maintenanceRequestAttrs(array $overrides = []): array
{
    return array_merge([
        'category' => 'plumbing',
        'priority' => 'normal',
        'title' => 'Kitchen sink leaking',
        'description' => 'Water pools under the sink whenever the tap runs.',
    ], $overrides);
}
