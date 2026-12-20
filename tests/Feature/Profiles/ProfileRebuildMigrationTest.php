<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase R1 — the legacy upgrade path, executed against the REAL migrations:
 * roll back the 12 R1 migrations (down()s restore the pre-R1 shapes), plant
 * genuinely legacy-shaped rows (NULL workspace attribution, plaintext ID
 * columns), then replay the migrations forward and verify the whole M-set:
 * workspace attribution (attach / duplicate / quarantine), the identity
 * backfill (registry rows + bank encryption) and the destructive finalize
 * (legacy column drop + NOT NULL) gated by V1–V6.
 */
beforeEach(function () {
    $this->vault = app(IdentityVault::class);
    $this->seed(RoleAndPermissionSeeder::class); // Owner/Client roles for team attribution

    // Roll the property-foundation + listings + acquisition + viewings +
    // leases waves back with the R1 set — the down()s rebuild the pre-R1
    // shapes: owner_profiles regains id_type/id_number/id_expiry_date and
    // loses the workspace/registry columns; workspaces/profiles data stays.
    // (Originally the 12 R1 migrations alone; the waves after them are
    // R2 ×8, R3 ×2, R4 ×9, R5 ×6, R6 ×6, R7 ×9, R8 ×6 and R9 ×1 — 47 — plus
    // the two 2026_12_19_* W1 pgsql-only migrations, which are recorded
    // no-ops on SQLite but still occupy the wave ledger — so the wave is
    // now 61.
    // The semantics are unchanged: everything after Phase 01 rolls back,
    // then replays forward.)
    Artisan::call('migrate:rollback', ['--step' => 61]);

    foreach ([
        'create_property_types_table', 'create_identity_registry_table',
        'augment_owner_profiles', 'augment_client_profiles',
        'backfill_profile_workspaces', 'backfill_identity_registry',
        'finalize_profiles', 'create_client_preferences_table',
        'create_client_preferred_islands_table', 'create_client_preferred_local_areas_table',
        'create_client_preferred_property_types_table', 'backfill_client_preferences',
    ] as $name) {
        expect(DB::table('migrations')->where('migration', 'like', "%{$name}")->exists())->toBeFalse();
    }

    // Legacy shape restored: the pre-R1 identity columns exist again and the
    // registry table is gone.
    expect(Schema::hasColumn('owner_profiles', 'id_number'))->toBeTrue();
    expect(Schema::hasTable('identity_registry'))->toBeFalse();
});

it('replays the full upgrade path over legacy rows', function () {
    $wsA = Workspace::factory()->create();
    $wsB = Workspace::factory()->create();

    // Owner A: role held in TWO workspaces → the profile must be duplicated.
    $dualRoleUser = User::factory()->create();
    grantRoleOnWorkspace($dualRoleUser, 'Owner', $wsA);
    grantRoleOnWorkspace($dualRoleUser, 'Owner', $wsB);
    $dualProfileId = DB::table('owner_profiles')->insertGetId([
        'user_id' => $dualRoleUser->id, 'id_type' => 'national_id',
        'id_number' => 'A012345', 'payout_method' => 'bank_transfer',
        'bank_account_number' => '7700123456', 'payout_notes' => 'Legacy payout note',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    // Owner B: role held in wsB only → attributed normally (the quarantined
    // no-role case has its own test: it must abort finalize with V1).
    $ownerBUser = User::factory()->create();
    grantRoleOnWorkspace($ownerBUser, 'Owner', $wsB);
    $ownerBId = DB::table('owner_profiles')->insertGetId([
        'user_id' => $ownerBUser->id, 'id_type' => 'national_id',
        'id_number' => 'A9990002', 'payout_method' => 'cash',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    // Client C: single workspace + legacy preferences to parse. (Client
    // profiles never carried identity columns — their registry links are
    // established through the write-through path, covered by
    // IdentityRegistryTest / the demo seeder test.)
    $clientUser = User::factory()->create();
    grantRoleOnWorkspace($clientUser, 'Client', $wsA);
    $clientId = DB::table('client_profiles')->insertGetId([
        'user_id' => $clientUser->id, 'furnished' => 'any', 'currency' => 'MVR',
        'min_bedrooms' => 1, 'max_bedrooms' => 2, 'max_rent_budget' => 25000,
        'preferred_islands' => 'Malé, Hulhumalé',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->seed(GeographySeeder::class); // islands for the preference parse

    Artisan::call('migrate');

    // ── M6: workspace attribution ────────────────────────────────────────
    $dualRows = DB::table('owner_profiles')->where('user_id', $dualRoleUser->id)->get();
    expect($dualRows)->toHaveCount(2)
        ->and($dualRows->pluck('workspace_id')->sort()->values()->all())
        ->toEqualCanonicalizing([$wsA->id, $wsB->id]);

    expect(DB::table('owner_profiles')->where('id', $ownerBId)->value('workspace_id'))->toBe($wsB->id)
        ->and(DB::table('client_profiles')->where('id', $clientId)->value('workspace_id'))->toBe($wsA->id);

    // ── M7: identity backfill ────────────────────────────────────────────
    $dualWorkspaceIds = $dualRows->pluck('workspace_id')->all();
    $firstDual = $dualRows->firstWhere('workspace_id', $wsA->id);
    expect($firstDual->identity_registry_id)->not->toBeNull();

    $registry = DB::table('identity_registry')->where('id', $firstDual->identity_registry_id)->first();
    expect($registry->workspace_id)->toBe($wsA->id)
        ->and($registry->document_type)->toBe('national_id')
        ->and($registry->id_hash)->toBe($this->vault->blindHash('national_id', 'A012345'))
        ->and($registry->id_number_encrypted)->not->toContain('A012345');

    // Bank fields encrypted in place — encrypted-cast format so the model
    // casts keep reading them transparently.
    expect($firstDual->bank_account_number)->not->toBe('7700123456')
        ->and(Crypt::decryptString($firstDual->bank_account_number))->toBe('7700123456')
        ->and(Crypt::decryptString($firstDual->payout_notes))->toBe('Legacy payout note');

    // Owner B got its own registry row; the dual-role owner's two rows
    // each link a registry row of their own workspace (cross-workspace
    // duplicates allowed by AD-05): 1 (wsA) + 1 (wsB) + 1 (owner B) = 3.
    expect(DB::table('owner_profiles')->where('id', $ownerBId)->value('identity_registry_id'))->not->toBeNull()
        ->and(DB::table('identity_registry')->count())->toBe(3);

    // ── M8/finalize: legacy columns dropped, workspace NOT NULL ──────────
    expect(Schema::hasColumn('owner_profiles', 'id_number'))->toBeFalse()
        ->and(Schema::hasColumn('owner_profiles', 'id_type'))->toBeFalse()
        ->and(Schema::hasColumn('owner_profiles', 'id_expiry_date'))->toBeFalse()
        ->and(Schema::hasTable('identity_registry'))->toBeTrue();

    // NOT NULL enforcement: a raw NULL-workspace insert must fail.
    $noRoleUser = User::factory()->create();
    expect(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => null, 'user_id' => $noRoleUser->id, 'status' => 'pending',
        'payout_method' => 'bank_transfer', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    // ── M13: preference backfill ─────────────────────────────────────────
    $default = DB::table('client_preferences')->where('client_profile_id', $clientId)->where('is_default', true)->first();
    expect($default)->not->toBeNull()
        ->and($default->min_bedrooms)->toBe(1)
        ->and($default->max_bedrooms)->toBe(2)
        ->and((float) $default->max_budget)->toBe(25000.0)
        ->and(DB::table('client_preferred_islands')->where('client_profile_id', $clientId)->count())->toBe(2);
});

it('fails loudly at finalize (V1) and drops nothing when a quarantined row remains', function () {
    // Role held nowhere → quarantine.
    $orphanUser = User::factory()->create();
    $orphanId = DB::table('owner_profiles')->insertGetId([
        'user_id' => $orphanUser->id, 'id_type' => 'national_id',
        'id_number' => 'A9990002', 'payout_method' => 'cash',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    // The forward replay must abort at finalize_profiles with V1.
    try {
        Artisan::call('migrate');
        $this->fail('finalize_profiles should have aborted with a V1 report');
    } catch (Throwable $e) {
        expect($e->getMessage())->toContain('V1');
    }

    // Nothing was dropped — the legacy columns survive, data intact.
    expect(Schema::hasColumn('owner_profiles', 'id_number'))->toBeTrue()
        ->and(DB::table('owner_profiles')->where('id', $orphanId)->value('id_number'))->toBe('A9990002');
});

it('keeps the finalize idempotent-safe by never running its drops twice', function () {
    // A clean replay (no quarantined rows) completes; a second replay is a
    // no-op because the migrations are already recorded.
    $ws = Workspace::factory()->create();
    $user = User::factory()->create();
    grantRoleOnWorkspace($user, 'Owner', $ws);
    DB::table('owner_profiles')->insertGetId([
        'user_id' => $user->id, 'id_type' => 'national_id', 'id_number' => 'A012345',
        'payout_method' => 'bank_transfer', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Artisan::call('migrate');
    Artisan::call('migrate'); // replay — all recorded, no-op

    expect(Schema::hasColumn('owner_profiles', 'id_number'))->toBeFalse()
        ->and(DB::table('identity_registry')->count())->toBe(1);
});
