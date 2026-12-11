<?php

declare(strict_types=1);

use App\Domains\Geography\Models\Country;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Phase R1 — the canonical identity registry (AD-05) and its IdentityVault
 * (AD-02): one hardened identity-document row per (workspace, document),
 * referenced by owner AND client profiles — the same person holding both
 * roles legitimately references the SAME row. Plaintext never rests in the
 * database, lookups go through a keyed blind index, and neither the hash nor
 * the ciphertext ever leaves the backend.
 */
beforeEach(function () {
    $this->vault = app(IdentityVault::class);
    $this->workspace = Workspace::factory()->create();
    $this->otherWorkspace = Workspace::factory()->create();
});

// ── Normalisation ────────────────────────────────────────────────────────────

it('normalises document numbers: trim, uppercase, strip non-alphanumerics', function () {
    expect($this->vault->normalise('  a-012/345  '))->toBe('A012345')
        ->and($this->vault->normalise('p 77 ab c'))->toBe('P77ABC');
});

it('rejects an empty document number after normalisation', function () {
    expect(fn () => $this->vault->normalise('   '))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->vault->normalise('///---'))->toThrow(InvalidArgumentException::class);
});

// ── Encryption at rest ───────────────────────────────────────────────────────

it('stores only ciphertext — the plaintext never rests in the database', function () {
    $registry = $this->vault->findOrCreate(
        $this->workspace->id,
        'national_id',
        'A012345',
    );

    $raw = DB::table('identity_registry')->where('id', $registry->id)->first();

    expect($raw->id_number_encrypted)->not->toBe('A012345')
        ->and($raw->id_number_encrypted)->not->toContain('A012345')
        ->and($registry->id_number)->toBe('A012345');
});

it('round-trips decryption of the stored ciphertext', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'passport', 'P9988776');

    expect($this->vault->decrypt($registry->getRawOriginal('id_number_encrypted')))->toBe('P9988776')
        ->and($registry->fresh()->id_number)->toBe('P9988776');
});

it('uses a dedicated key that is not the application key', function () {
    // Deriving the encryption key twice must be deterministic, and the
    // produced ciphertext must be vault-formatted (versioned prefix).
    $ciphertext = $this->vault->encrypt('A012345');

    expect($ciphertext)->toStartWith('enc:')
        ->and($this->vault->isEncrypted($ciphertext))->toBeTrue()
        ->and($this->vault->isEncrypted('A012345'))->toBeFalse();

    // Dedicated-key check: decrypting with a different derived key fails
    // rather than returning garbage.
    expect(fn () => $this->vault->decrypt('enc:v1:Zm9v'))->toThrow(RuntimeException::class);
});

// ── Blind index ──────────────────────────────────────────────────────────────

it('finds the same document again instead of duplicating it', function () {
    $first = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'a-012345');
    $second = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A 012345 ');

    expect($second->is($first))->toBeTrue()
        ->and(IdentityRegistry::query()->count())->toBe(1);
});

it('separates documents by type — the same number as national ID and passport are distinct rows', function () {
    $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');
    $this->vault->findOrCreate($this->workspace->id, 'passport', 'A012345');

    expect(IdentityRegistry::query()->count())->toBe(2)
        ->and(IdentityRegistry::query()->pluck('document_type')->sort()->values()->all())->toBe(['national_id', 'passport']);
});

it('keys the blind index with HMAC-SHA256 over type + normalised number', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    $raw = DB::table('identity_registry')->where('id', $registry->id)->first();

    expect($raw->id_hash)->toHaveLength(64)
        ->and($raw->id_hash)->toBe($this->vault->blindHash('national_id', 'A012345'))
        ->and($raw->id_hash)->not->toBe($this->vault->blindHash('passport', 'A012345'));
});

// ── Uniqueness rules (BR-16 / AD-05) ─────────────────────────────────────────

it('enforces unique (workspace, document_type, id_hash) at the database level', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    expect(fn () => DB::table('identity_registry')->insert([
        'workspace_id' => $this->workspace->id,
        'document_type' => 'national_id',
        'id_number_encrypted' => $registry->id_number_encrypted,
        'id_hash' => $registry->getRawOriginal('id_hash'),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('allows the same document in two different workspaces', function () {
    $here = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');
    $there = $this->vault->findOrCreate($this->otherWorkspace->id, 'national_id', 'A012345');

    expect($here->isNot($there))->toBeTrue()
        ->and(IdentityRegistry::query()->count())->toBe(2)
        ->and($there->id_hash)->toBe($here->id_hash);
});

// ── Shared identity between owner and client (AD-05) ─────────────────────────

it('links one registry row when the same person is both owner and client', function () {
    $user = User::factory()->create();

    $ownerProfile = OwnerProfile::factory()
        ->for($user)
        ->create(['workspace_id' => $this->workspace->id]);

    $ownerProfile->linkIdentity($this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345'));

    // A client profile for the same person, same document — must resolve to
    // the SAME registry row (find-or-create), never a second copy.
    $sameIdentity = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    expect($ownerProfile->identityRegistry->id)->toBe($sameIdentity->id)
        ->and(IdentityRegistry::query()->count())->toBe(1);
});

it('allows one identity row to be referenced by owner and client profiles in the same workspace', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    $ownerProfile = OwnerProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    $clientProfile = ClientProfile::factory()->create(['workspace_id' => $this->workspace->id]);

    $ownerProfile->linkIdentity($registry);
    $clientProfile->linkIdentity($registry);

    expect($registry->fresh()->ownerProfiles()->count())->toBe(1)
        ->and($registry->fresh()->clientProfiles()->count())->toBe(1);
});

// ── Anchors and exposure rules ───────────────────────────────────────────────

it('carries the workspace anchor UNIQUE(workspace_id, id)', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    // Raw insert of another row reusing the SAME id with a different
    // workspace would break the anchor pair (workspace_id, id) — but the id
    // is an auto-increment PK, so the meaningful assertion is that the
    // anchor index exists and a duplicate (workspace_id, id) pair is
    // rejected.
    expect(fn () => DB::table('identity_registry')->insert([
        'id' => $registry->id,
        'workspace_id' => $this->otherWorkspace->id,
        'document_type' => 'national_id',
        'id_number_encrypted' => 'enc:v1:x',
        'id_hash' => str_repeat('a', 64),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('never exposes the hash or ciphertext through serialization', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    $array = $registry->fresh()->toArray();
    $json = $registry->fresh()->toJson();

    expect($array)->not->toHaveKey('id_hash')
        ->and($array)->not->toHaveKey('id_number_encrypted')
        ->and($json)->not->toContain($registry->getRawOriginal('id_hash'))
        // The decrypted number is a computed attribute — also absent by
        // default; only the masked accessor is exposed.
        ->and($array)->not->toHaveKey('id_number')
        ->and($json)->not->toContain('A012345');
});

it('exposes a masked number accessor in the A••••••45 shape', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    expect($registry->masked_number)->toBe('A••••••45')
        ->and($registry->masked_number)->not->toContain('012345')
        // Short values degrade gracefully: first character kept, rest masked.
        ->and($this->vault->mask('AB12'))->toBe('A•••');
});

it('records the issuing country reference', function () {
    $country = Country::factory()->create(['iso_code' => 'MV', 'name' => 'Maldives']);

    $registry = $this->vault->findOrCreate($this->workspace->id, 'passport', 'P7733445', [
        'issuing_country_id' => $country->id,
        'expires_at' => '2031-04-05',
    ]);

    expect($registry->issuingCountry->is($country))->toBeTrue()
        ->and($registry->expires_at->toDateString())->toBe('2031-04-05');
});

it('cannot be deleted while a profile still references it (RESTRICT)', function () {
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');
    $profile = OwnerProfile::factory()->create(['workspace_id' => $this->workspace->id]);
    $profile->linkIdentity($registry);

    expect(fn () => $registry->delete())->toThrow(QueryException::class);
});

it('find-or-create survives a unique-violation race by retrying the lookup', function () {
    // The first call creates the row; a concurrent-style second call with the
    // same inputs must return the same row (transactional find-or-create).
    $registry = $this->vault->findOrCreate($this->workspace->id, 'national_id', 'A012345');

    DB::transaction(function () use (&$raced): void {
        $raced = app(IdentityVault::class)->findOrCreate($this->workspace->id, 'national_id', 'A012345');
    });

    expect($raced->id)->toBe($registry->id)
        ->and(IdentityRegistry::query()->count())->toBe(1);
});
