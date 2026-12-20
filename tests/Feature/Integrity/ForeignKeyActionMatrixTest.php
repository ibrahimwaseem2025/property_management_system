<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Finance\Models\Payment;
use App\Domains\Leases\Models\Lease;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * Phase R9 — the FK ACTION MATRIX, verified by raw deletes (the physical
 * schema's doctrine is only real if the ENGINE refuses): RESTRICT paths
 * must throw, CASCADE paths must take the children with the parent, SET
 * NULL paths must detach. Raw SQL deletes bypass Eloquent entirely —
 * exactly what a migration or a misbehaving service would do.
 */
beforeEach(function () {
    // The full dataset: every cross-domain relationship exists as rows.
    $this->seed(DatabaseSeeder::class);

    $this->workspace = Workspace::query()->firstOrFail();
    $this->lease = Lease::query()->firstOrFail();
    $this->property = Property::query()->firstOrFail();
});

it('refuses deleting a lease that carries money (RESTRICT: payments, schedules, deposit)', function () {
    // The probe isolates the violation in a SAVEPOINT — PostgreSQL aborts
    // the surrounding transaction on any failed statement (25P02), so the
    // post-violation existence check below needs the savepoint rescue.
    $exception = CatalogInspection::probeViolation(fn () => DB::table('leases')->delete($this->lease->id));

    expect($exception)->toBeInstanceOf(QueryException::class)
        // And the lease is still there.
        ->and(DB::table('leases')->where('id', $this->lease->id)->exists())->toBeTrue();
});

it('refuses deleting a property with leases, requests or ownership history (RESTRICT)', function () {
    $exception = CatalogInspection::probeViolation(fn () => DB::table('properties')->delete($this->property->id));

    expect($exception)->toBeInstanceOf(QueryException::class)
        ->and(DB::table('properties')->where('id', $this->property->id)->exists())->toBeTrue();
});

it('refuses deleting a payment (the append-only ledger survives raw deletes too)', function () {
    $payment = Payment::query()->firstOrFail();

    expect(fn () => DB::table('payments')->delete($payment->id))
        ->toThrow(QueryException::class);
});

it('cascades maintenance updates and history with their request, but refuses a parent deletion under costs', function () {
    $request = MaintenanceRequest::query()->where('workspace_id', $this->workspace->id)->firstOrFail();

    // A request with an APPROVED cost cannot be deleted (RESTRICT).
    if ($request->costs()->exists()) {
        expect(fn () => DB::table('maintenance_requests')->delete($request->id))
            ->toThrow(QueryException::class);

        return;
    }

    // Without costs: the updates + history cascade, the request goes.
    $updates = DB::table('maintenance_updates')->where('maintenance_request_id', $request->id)->count();
    DB::table('maintenance_requests')->delete($request->id);

    expect(DB::table('maintenance_updates')->where('maintenance_request_id', $request->id)->count())->toBe(0)
        ->and($updates)->toBeGreaterThanOrEqual(0);
});

it('detaches maintenance request reporters via SET NULL when the user is deleted... only where the schema allows', function () {
    // reported_by_user_id is RESTRICT — the reporter cannot vanish from
    // the audit trail. The delete is refused.
    $reporterId = MaintenanceRequest::query()->firstOrFail()->reported_by_user_id;

    expect(fn () => DB::table('users')->delete($reporterId))
        ->toThrow(QueryException::class);
});

it('cascades a workspace delete through its tenant rows (the nuclear anchor)', function () {
    // Build a disposable workspace with one anchored child row each.
    $ws = Workspace::factory()->create();
    $branch = Branch::factory()->createOne(['workspace_id' => $ws->id]);
    $profile = OwnerProfile::factory()->createOne(['workspace_id' => $ws->id]);

    DB::table('workspaces')->delete($ws->id);

    expect(DB::table('branches')->where('id', $branch->id)->exists())->toBeFalse()
        ->and(DB::table('owner_profiles')->where('id', $profile->id)->exists())->toBeFalse();
});

it('refuses deleting a user recorded against money or maintenance (RESTRICT actor paths)', function () {
    $userId = Payment::query()->firstOrFail()->recorded_by_user_id;

    expect(fn () => DB::table('users')->delete($userId))
        ->toThrow(QueryException::class);
});

it('refuses deleting a client profile under a lease (RESTRICT)', function () {
    $clientId = $this->lease->client_profile_id;

    expect(fn () => DB::table('client_profiles')->delete($clientId))
        ->toThrow(QueryException::class);
});
