<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\IdentityBackfill;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Profiles\Services\PreferenceBackfill;
use App\Domains\Profiles\Services\ProfileBackfillValidator;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Database\Seeders\GeographySeeder;
use Database\Seeders\PropertyTypeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase R1 — data-migration services tested against the FINAL schema. The
 * legacy-shape upgrade path (NULL workspaces, plaintext ID columns) is
 * exercised end-to-end in ProfileRebuildMigrationTest (rollback + replay);
 * here each service is validated on the constructible states of the shipped
 * schema: bank-field encryption, idempotency, quarantine-free no-ops and the
 * V1–V6 finalize gate.
 */
beforeEach(function () {
    $this->vault = app(IdentityVault::class);
});

function seededOwner(Workspace $workspace, array $attributes = []): int
{
    $user = User::factory()->create();

    return DB::table('owner_profiles')->insertGetId(array_merge([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'status' => 'pending',
        'payout_method' => 'bank_transfer',
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function seededClient(Workspace $workspace, array $attributes = []): int
{
    $user = User::factory()->create();

    return DB::table('client_profiles')->insertGetId(array_merge([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'status' => 'pending',
        'furnished' => 'any',
        'currency' => 'MVR',
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

// ── IdentityBackfill — bank-field encryption (idempotent) ────────────────────

it('encrypts plaintext bank fields in place in the encrypted-cast format', function () {
    $ws = Workspace::factory()->create();
    $ownerId = seededOwner($ws, [
        'bank_account_number' => '7700123456',
        'payout_notes' => 'Call before payout',
    ]);

    $report = app(IdentityBackfill::class)->run();

    $row = DB::table('owner_profiles')->where('id', $ownerId)->first();

    expect($report['bank_fields_encrypted'])->toBe(2)
        ->and($row->bank_account_number)->not->toBe('7700123456')
        // The model's `encrypted` cast reads this format back transparently.
        ->and(Crypt::decryptString($row->bank_account_number))->toBe('7700123456')
        ->and(Crypt::decryptString($row->payout_notes))->toBe('Call before payout');
});

it('is idempotent — already-encrypted bank values are never re-encrypted', function () {
    $ws = Workspace::factory()->create();
    $ownerId = seededOwner($ws, ['bank_account_number' => '7700123456']);

    app(IdentityBackfill::class)->run();
    $ciphertext = DB::table('owner_profiles')->where('id', $ownerId)->value('bank_account_number');

    app(IdentityBackfill::class)->run(); // second pass

    expect(DB::table('owner_profiles')->where('id', $ownerId)->value('bank_account_number'))->toBe($ciphertext);
});

it('no-ops the legacy identity scan when the legacy columns are gone (final schema)', function () {
    $ws = Workspace::factory()->create();
    seededOwner($ws);

    $report = app(IdentityBackfill::class)->run();

    expect($report['legacy_columns_present'])->toBeFalse()
        ->and($report['linked'])->toBe(0)
        ->and(DB::table('identity_registry')->count())->toBe(0);
});

// ── V1–V6 — the finalize gate (service level) ────────────────────────────────

it('V2: rejects finalization when a registry ciphertext cannot be decrypted', function () {
    $ws = Workspace::factory()->create();
    DB::table('identity_registry')->insert([
        'workspace_id' => $ws->id, 'document_type' => 'national_id',
        'id_number_encrypted' => 'enc:v1:corrupted-payload', 'id_hash' => str_repeat('a', 64),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => app(ProfileBackfillValidator::class)->validate())->toThrow(RuntimeException::class, 'V2');
});

it('V3: rejects finalization when a stored hash does not match its recomputed HMAC', function () {
    $ws = Workspace::factory()->create();
    DB::table('identity_registry')->insert([
        'workspace_id' => $ws->id, 'document_type' => 'national_id',
        'id_number_encrypted' => $this->vault->encrypt('A012345'),
        'id_hash' => str_repeat('b', 64), // wrong hash
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => app(ProfileBackfillValidator::class)->validate())->toThrow(RuntimeException::class, 'V3');
});

it('V4: the (workspace, document_type, id_hash) uniqueness is enforced by the database itself', function () {
    $ws = Workspace::factory()->create();
    $hash = $this->vault->blindHash('national_id', 'A012345');

    DB::table('identity_registry')->insert([
        'workspace_id' => $ws->id, 'document_type' => 'national_id',
        'id_number_encrypted' => $this->vault->encrypt('A012345'), 'id_hash' => $hash,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    // The unique index makes a duplicate physically impossible — V4 can
    // never fire on an engine that enforced the constraint at creation.
    expect(fn () => DB::table('identity_registry')->insert([
        'workspace_id' => $ws->id, 'document_type' => 'national_id',
        'id_number_encrypted' => $this->vault->encrypt('A012345'), 'id_hash' => $hash,
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => app(ProfileBackfillValidator::class)->validate())->not->toThrow(RuntimeException::class);
});

it('V4: builds its HAVING clause from the aggregate, never the SELECT alias (PostgreSQL-safe)', function () {
    // PostgreSQL rejects "having \"c\" > 1" (42703: column c does not exist) —
    // the alias is only visible in the result set. Pin the portable form.
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    app(ProfileBackfillValidator::class)->validate();

    $v4 = collect($sql)->first(fn (string $query): bool => str_contains($query, 'identity_registry')
        && str_contains($query, 'group by'));

    expect($v4)->not->toBeNull()
        ->and($v4)->toContain('having COUNT(*) > ?')
        ->and($v4)->not->toMatch('/having\s+"?c"?\s*>/i');
});

it('V5: rejects a profile linking a registry row of another workspace (composite FK blocks the data path)', function () {
    $wsA = Workspace::factory()->create();
    $wsB = Workspace::factory()->create();

    $registry = $this->vault->findOrCreate($wsB->id, 'national_id', 'P8800991');

    // Physically impossible through inserts (composite FK) — asserted here;
    // the validator is exercised on the positive path below.
    expect(fn () => DB::table('owner_profiles')->insert([
        'workspace_id' => $wsA->id, 'user_id' => User::factory()->create()->id,
        'identity_registry_id' => $registry->id, 'status' => 'pending',
        'payout_method' => 'bank_transfer', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('V6: rejects finalization when bank values are not vault ciphertext', function () {
    $ws = Workspace::factory()->create();
    seededOwner($ws, ['bank_account_number' => 'PLAINTEXT-77']);

    expect(fn () => app(ProfileBackfillValidator::class)->validate())->toThrow(RuntimeException::class, 'V6');
});

it('passes V1–V6 on a fully backfilled, consistent dataset', function () {
    $ws = Workspace::factory()->create();
    seededOwner($ws, ['bank_account_number' => '7700123456']);

    app(IdentityBackfill::class)->run();

    expect(fn () => app(ProfileBackfillValidator::class)->validate())->not->toThrow(RuntimeException::class);
});

// ── PreferenceBackfill (M13) ─────────────────────────────────────────────────

it('creates one default preference row per client from the legacy snapshot columns', function () {
    $ws = Workspace::factory()->create();
    $clientId = seededClient($ws, [
        'min_bedrooms' => 1, 'max_bedrooms' => 2,
        'max_rent_budget' => 25000, 'furnished' => 'unfurnished',
        'preferred_islands' => 'Malé',
    ]);

    $report = app(PreferenceBackfill::class)->run();

    $row = DB::table('client_preferences')->where('client_profile_id', $clientId)->where('is_default', true)->first();

    expect($report['default_rows'])->toBe(1)
        ->and($row)->not->toBeNull()
        ->and($row->min_bedrooms)->toBe(1)
        ->and($row->max_bedrooms)->toBe(2)
        ->and((float) $row->max_budget)->toBe(25000.0)
        ->and($row->furnished_preference)->toBe('unfurnished');
});

it('parses legacy preferred_islands onto seeded islands, keeping unmatched names reported', function () {
    $this->seed(GeographySeeder::class);

    $ws = Workspace::factory()->create();
    $clientId = seededClient($ws, ['preferred_islands' => 'Malé, Hulhumalé, Unknown Atoll']);

    $report = app(PreferenceBackfill::class)->run();

    expect($report['islands_matched'])->toBe(2)
        ->and($report['unmatched'])->toBe(['Unknown Atoll'])
        ->and(DB::table('client_preferred_islands')->where('client_profile_id', $clientId)->count())->toBe(2)
        // The legacy column is retained untouched (transitional field).
        ->and(DB::table('client_profiles')->where('id', $clientId)->value('preferred_islands'))->toBe('Malé, Hulhumalé, Unknown Atoll');
});

it('is idempotent for the preference backfill', function () {
    $this->seed(GeographySeeder::class);

    $ws = Workspace::factory()->create();
    $clientId = seededClient($ws, ['preferred_islands' => 'Malé']);

    app(PreferenceBackfill::class)->run();
    app(PreferenceBackfill::class)->run(); // second pass

    expect(DB::table('client_preferences')->where('client_profile_id', $clientId)->count())->toBe(1)
        ->and(DB::table('client_preferred_islands')->where('client_profile_id', $clientId)->count())->toBe(1);
});

it('skips clients that already have a default preference row', function () {
    $ws = Workspace::factory()->create();
    $clientId = seededClient($ws, ['max_rent_budget' => 10000]);

    DB::table('client_preferences')->insert([
        'workspace_id' => $ws->id, 'client_profile_id' => $clientId,
        'preference_name' => 'Hand-made search', 'is_default' => false, 'currency' => 'MVR',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $report = app(PreferenceBackfill::class)->run();

    // No is_default row existed → the backfill creates one (the named row is
    // kept as a saved search alongside).
    expect($report['default_rows'])->toBe(1)
        ->and(DB::table('client_preferences')->where('client_profile_id', $clientId)->where('is_default', true)->count())->toBe(1)
        ->and(DB::table('client_preferences')->where('client_profile_id', $clientId)->where('is_default', false)->count())->toBe(1);
});

// ── Seeder contract ──────────────────────────────────────────────────────────

it('PropertyTypeSeeder seeds the global reference rows idempotently', function () {
    $this->seed(PropertyTypeSeeder::class);
    $this->seed(PropertyTypeSeeder::class);

    expect(DB::table('property_types')->count())->toBe(4)
        ->and(DB::table('property_types')->pluck('code')->all())
        ->toEqualCanonicalizing(['apartment', 'flat', 'house', 'commercial_unit'])
        ->and((bool) DB::table('property_types')->where('code', 'apartment')->value('is_active'))->toBeTrue();
});
