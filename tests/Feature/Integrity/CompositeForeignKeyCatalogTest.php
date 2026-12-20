<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * H1.4 — the composite workspace-FK doctrine, verified against the LIVE
 * engine catalog and by REAL violations (not just shapes):
 *
 * - PostgreSQL: zero single-column FKs to anchored parents remain (the
 *   last R9-D1 edge — `property_registration_history →
 *   property_registrations` — was converted by the H1.4 migration); the
 *   composite edges demonstrably REJECT cross-workspace references at the
 *   engine level; the preference-deletion behaviour (D-8) is verified
 *   against the live engine.
 * - SQLite keeps its registered deviation (the exception list) and the
 *   engine-level rejections run there too — the migrations are shared, so
 *   composite edges exist on both engines.
 */
beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->workspace = Workspace::query()->firstOrFail();
    $this->foreignWorkspace = Workspace::factory()->create();
});

/**
 * Assert the operation throws, and on PostgreSQL additionally that the
 * named composite FK is what fired (no vacuous constraint collision).
 */
function expect_composite_fk_violation(callable $operation, string $pgConstraint): void
{
    $exception = CatalogInspection::probeViolation($operation);

    expect($exception)->toBeInstanceOf(QueryException::class);

    if ($exception !== null && CatalogInspection::isPgsql()) {
        expect($exception->getMessage())->toContain($pgConstraint);
    }
    // On SQLite the shared composite FK catches it as well (the pragma
    // enforces foreign keys); the message text differs by engine.
}

it('carries zero single-column foreign keys to anchored parents on PostgreSQL (the last R9-D1 edge converted)', function () {
    if (! CatalogInspection::isPgsql()) {
        $this->markTestSkipped('SQLite keeps the registered R9-D1 deviation.');

        return;
    }

    $anchored = collect(CatalogInspection::anchoredBusinessTables());
    $violations = [];

    foreach (CatalogInspection::tableNames()
        ->reject(fn ($t) => in_array($t, CatalogInspection::sweepSkippedTables(), true)) as $table) {
        // R9-D2 doctrine: pure-cascade children carry NO workspace_id and
        // ride the parent chain — their single-column FKs are by design
        // and excluded from the composite requirement.
        if (! Schema::hasColumn((string) $table, 'workspace_id')) {
            continue;
        }

        foreach (CatalogInspection::foreignKeyEdges((string) $table) as $edge) {
            if (count($edge['columns']) !== 1 || $edge['parent'] === $table) {
                continue;
            }

            // Kit/global parents (users, workspaces) are not workspace-
            // anchored; branches and file_items ride their own dedicated
            // assertions in the anchor suite.
            if (in_array($edge['parent'], ['users', 'workspaces', 'branches', 'file_items'], true)) {
                continue;
            }

            if ($anchored->contains($edge['parent'])) {
                $violations[] = "{$table} → {$edge['parent']} (".implode(',', $edge['columns']).')';
            }
        }
    }

    expect(implode(' | ', $violations))->toBe('');
});

it('keeps the SQLite registered deviation intact (single-column registration-history FK on SQLite)', function () {
    if (CatalogInspection::isPgsql()) {
        $this->markTestSkipped('PostgreSQL converted the edge (zero-exception test).');

        return;
    }

    $edge = CatalogInspection::foreignKeyEdges('property_registration_history')
        ->first(fn (array $edge) => $edge['parent'] === 'property_registrations');

    expect($edge)->not->toBeNull()
        ->and(count($edge['columns']))->toBe(1)
        ->and($edge['on_delete'])->toBe('CASCADE');
});

it('registers the composite registration-history FK with CASCADE on PostgreSQL', function () {
    if (! CatalogInspection::isPgsql()) {
        $this->markTestSkipped('PostgreSQL-only assertion.');

        return;
    }

    $edge = CatalogInspection::foreignKeyEdges('property_registration_history')
        ->first(fn (array $edge) => $edge['parent'] === 'property_registrations' && count($edge['columns']) === 2);

    expect($edge)->not->toBeNull()
        ->and($edge['columns'])->toBe(['workspace_id', 'registration_id'])
        ->and($edge['on_delete'])->toBe('CASCADE');
});

it('rejects a cross-workspace preference reference on property_matches (engine-level)', function () {
    $workspaceId = $this->workspace->id;

    $foreignProfileId = DB::table('client_profiles')->insertGetId([
        'workspace_id' => $this->foreignWorkspace->id,
        'user_id' => DB::table('users')->value('id'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $foreignPreferenceId = DB::table('client_preferences')->insertGetId([
        'workspace_id' => $this->foreignWorkspace->id,
        'client_profile_id' => $foreignProfileId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $localProfileId = DB::table('client_profiles')->where('workspace_id', $workspaceId)->value('id');
    $listing = DB::table('property_listings')->where('workspace_id', $workspaceId)->firstOrFail();

    expect_composite_fk_violation(function () use ($workspaceId, $foreignPreferenceId, $localProfileId, $listing): void {
        DB::table('property_matches')->insert([
            'workspace_id' => $workspaceId,
            'client_profile_id' => $localProfileId,
            'client_preference_id' => $foreignPreferenceId, // the cross-workspace reference
            'listing_id' => $listing->id,
            'property_unit_id' => $listing->property_unit_id,
            'match_source' => 'manual',
            'generated_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }, 'property_matches_workspace_preference_fk');
});

it('rejects a cross-workspace client reference on client_inquiries (engine-level)', function () {
    $workspaceId = $this->workspace->id;

    $foreignProfileId = DB::table('client_profiles')->insertGetId([
        'workspace_id' => $this->foreignWorkspace->id,
        'user_id' => DB::table('users')->value('id'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $localBranchId = DB::table('branches')->where('workspace_id', $workspaceId)->value('id');

    expect_composite_fk_violation(function () use ($workspaceId, $localBranchId, $foreignProfileId): void {
        DB::table('client_inquiries')->insert([
            'workspace_id' => $workspaceId,
            'branch_id' => $localBranchId,
            'inquiry_reference' => 'INQ-H14-0001',
            'source' => 'portal',
            'client_profile_id' => $foreignProfileId, // the cross-workspace reference
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }, 'client_inquiries_workspace_client_fk');
});

it('rejects a cross-workspace property reference on maintenance_requests (engine-level)', function () {
    $workspaceId = $this->workspace->id;

    $foreignBranchId = Branch::factory()->createOne(['workspace_id' => $this->foreignWorkspace->id])->id;

    $foreignPropertyId = DB::table('properties')->insertGetId([
        'workspace_id' => $this->foreignWorkspace->id,
        'property_code' => 'PRP-H14-FOREIGN',
        'property_type_id' => DB::table('property_types')->value('id'),
        'name' => 'Foreign property',
        'island_id' => DB::table('islands')->value('id'),
        'branch_id' => $foreignBranchId,
        'created_by_user_id' => DB::table('users')->value('id'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect_composite_fk_violation(function () use ($workspaceId, $foreignPropertyId): void {
        DB::table('maintenance_requests')->insert([
            'workspace_id' => $workspaceId,
            'branch_id' => DB::table('branches')->where('workspace_id', $workspaceId)->value('id'),
            'property_id' => $foreignPropertyId, // the cross-workspace reference
            'reported_by_user_id' => DB::table('users')->value('id'),
            'category' => 'plumbing',
            'title' => 'Foreign reference',
            'description' => 'Must be rejected by the composite foreign key.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }, 'maintenance_requests_workspace_property_fk');
});

it('rejects cross-workspace drift on lease_parties (the workspace column cannot move a row out of its lease)', function () {
    $workspaceId = $this->workspace->id;

    $lease = DB::table('leases')->where('workspace_id', $workspaceId)->firstOrFail();
    $localProfileId = DB::table('client_profiles')->where('workspace_id', $workspaceId)->value('id');

    $partyId = DB::table('lease_parties')->insertGetId([
        'workspace_id' => $workspaceId,
        'lease_id' => $lease->id,
        'party_role' => 'tenant',
        'client_profile_id' => $localProfileId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect_composite_fk_violation(function () use ($partyId): void {
        DB::table('lease_parties')->where('id', $partyId)->update([
            'workspace_id' => Workspace::factory()->create()->id,
        ]);
    }, 'lease_parties_workspace_');
});

it('blocks deleting a preference still referenced by a match run and allows unreferenced ones (D-8, verified live)', function () {
    $referenced = DB::table('match_runs')->whereNotNull('client_preference_id')->value('client_preference_id');

    expect($referenced)->not->toBeNull();

    // On PostgreSQL the composite ON DELETE SET NULL hits the children's
    // NOT NULL workspace_id (a 23502 not-null violation on match_runs);
    // on SQLite the same delete fails through the enforced composite FK.
    $exception = CatalogInspection::probeViolation(fn () => DB::table('client_preferences')->delete($referenced));

    expect($exception)->toBeInstanceOf(QueryException::class);

    if ($exception !== null && CatalogInspection::isPgsql()) {
        expect($exception->getMessage())->toContain('match_runs');
    }

    // An unreferenced preference deletes cleanly on BOTH engines.
    $unreferenced = DB::table('client_preferences AS c')
        ->leftJoin('match_runs AS m', function ($join): void {
            $join->on('m.workspace_id', '=', 'c.workspace_id')
                ->on('m.client_preference_id', '=', 'c.id');
        })
        ->whereNull('m.id')
        ->value('c.id');

    if ($unreferenced !== null) {
        expect(DB::table('client_preferences')->delete($unreferenced))->toBe(1);
    } else {
        $this->markTestSkipped('The seeded dataset has no unreferenced preference row.');
    }
});
