<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Services;

use App\Domains\Profiles\Models\IdentityRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * IdentityVault — the hardened identity pipeline (AD-02): every identity
 * document number is normalised, blind-indexed with HMAC-SHA256 (keyed with
 * a dedicated pepper) and encrypted at rest with a DEDICATED AES-256-GCM
 * key — never APP_KEY directly, never stored as plaintext.
 *
 * Key management:
 *  - Production: IDENTITY_ENCRYPTION_KEY / IDENTITY_BLIND_INDEX_KEY must be
 *    set (base64 or hex or any ≥32-char secret); the vault refuses to start
 *    without them.
 *  - Non-production (dev/test): a domain-separated HKDF-SHA256 derivation
 *    from APP_KEY stands in — separate keys per purpose, so the encryption
 *    and blind-index keys are NOT the application key, and re-deriving is
 *    deterministic across requests (a must for the blind index).
 *
 * Boundaries (enforced by design + tests):
 *  - Plaintext never reaches the database, logs or serialized output.
 *  - The hash is computed only here; lookups go through findOrCreate().
 *  - decrypt() is the single reveal path and is reserved for the vault.
 *
 * Ciphertext format: `enc:v1:<base64(iv|tag|ciphertext)>` — the versioned
 * prefix doubles as the "already encrypted" marker for the backfills.
 */
final class IdentityVault
{
    private const CIPHER = 'aes-256-gcm';

    private const IV_BYTES = 12;

    private const PREFIX = 'enc:v1:';

    public function __construct()
    {
        if (app()->environment('production')) {
            if (config('profiles.identity.encryption_key') === null || config('profiles.identity.blind_index_key') === null) {
                throw new RuntimeException(
                    'IDENTITY_ENCRYPTION_KEY and IDENTITY_BLIND_INDEX_KEY must be configured in production.',
                );
            }
        }
    }

    // ── Normalisation ────────────────────────────────────────────────────

    /**
     * Document-number normalisation: trim → uppercase → strip every
     * non-alphanumeric character. An empty result is a validation error —
     * callers must surface it as a 422, never store it.
     */
    public function normalise(string $raw): string
    {
        $normalised = Str::upper(preg_replace('/[^A-Za-z0-9]/', '', trim($raw)) ?? '');

        if ($normalised === '') {
            throw new InvalidArgumentException(
                'The document number contains no alphanumeric characters.',
            );
        }

        return $normalised;
    }

    // ── Blind index ──────────────────────────────────────────────────────

    /**
     * HMAC-SHA256 hex over `document_type + "\n" + normalised number`,
     * keyed with the dedicated pepper. The document type is part of the
     * input so a national ID and a passport with the same number remain
     * distinct documents.
     */
    public function blindHash(string $documentType, string $normalisedNumber): string
    {
        return hash_hmac('sha256', $documentType."\n".$normalisedNumber, $this->blindIndexKey());
    }

    // ── Encryption ───────────────────────────────────────────────────────

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);

        if ($ciphertext === false) {
            throw new RuntimeException('Identity encryption failed.');
        }

        return self::PREFIX.base64_encode($iv.$tag.$ciphertext);
    }

    public function decrypt(string $payload): string
    {
        $raw = base64_decode($this->stripPrefix($payload), true);

        if ($raw === false || strlen($raw) < self::IV_BYTES + 16) {
            throw new RuntimeException('The stored ciphertext is not a valid vault payload.');
        }

        $iv = substr($raw, 0, self::IV_BYTES);
        $tag = substr($raw, self::IV_BYTES, 16);
        $ciphertext = substr($raw, self::IV_BYTES + 16);

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $this->encryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);

        if ($plaintext === false) {
            throw new RuntimeException('The stored ciphertext failed to decrypt.');
        }

        return $plaintext;
    }

    public function isEncrypted(string $value): bool
    {
        return Str::startsWith($value, self::PREFIX);
    }

    // ── Masking ──────────────────────────────────────────────────────────

    /**
     * The masked display form (§10.4): `A012345` → `A••••••45` — first
     * character, fixed six bullets, last two characters. Short values keep
     * only the first character.
     */
    public function mask(string $plaintext): string
    {
        $length = mb_strlen($plaintext);

        if ($length <= 4) {
            return mb_substr($plaintext, 0, 1).str_repeat('•', max(0, $length - 1));
        }

        return mb_substr($plaintext, 0, 1).'••••••'.mb_substr($plaintext, -2);
    }

    // ── Registry operations ──────────────────────────────────────────────

    /**
     * Transactional find-or-create: resolve by the blind index inside the
     * workspace, create on miss, retry the lookup on a unique-violation
     * race (two concurrent callers normalising the same document). Rows are
     * ONLY created here — this is the single write path into the registry.
     *
     * @param  array{
     *     issuing_country_id?: int|null,
     *     issued_at?: Carbon|string|null,
     *     expires_at?: Carbon|string|null,
     * }  $attributes
     */
    public function findOrCreate(
        int $workspaceId,
        string $documentType,
        string $rawNumber,
        array $attributes = [],
        ?int $createdByUserId = null,
    ): IdentityRegistry {
        $normalised = $this->normalise($rawNumber);
        $hash = $this->blindHash($documentType, $normalised);

        $existing = IdentityRegistry::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->where('document_type', $documentType)
            ->where('id_hash', $hash)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($workspaceId, $documentType, $hash, $normalised, $attributes, $createdByUserId): IdentityRegistry {
                return IdentityRegistry::query()->withoutGlobalScopes()->create([
                    'workspace_id' => $workspaceId,
                    'document_type' => $documentType,
                    'id_number_encrypted' => $this->encrypt($normalised),
                    'id_hash' => $hash,
                    'issuing_country_id' => $attributes['issuing_country_id'] ?? null,
                    'issued_at' => $attributes['issued_at'] ?? null,
                    'expires_at' => $attributes['expires_at'] ?? null,
                    'created_by_user_id' => $createdByUserId,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Lost the race — the winner's row is ours to reuse.
            $existing = IdentityRegistry::query()
                ->withoutGlobalScopes()
                ->where('workspace_id', $workspaceId)
                ->where('document_type', $documentType)
                ->where('id_hash', $hash)
                ->firstOrFail();

            return $existing;
        }
    }

    /**
     * Recomputed lookup used by V3 validation — resolves a plaintext number
     * to its registry row without touching the ciphertext.
     */
    public function resolveByHash(int $workspaceId, string $documentType, string $rawNumber): ?IdentityRegistry
    {
        return IdentityRegistry::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->where('document_type', $documentType)
            ->where('id_hash', $this->blindHash($documentType, $this->normalise($rawNumber)))
            ->first();
    }

    // ── Key derivation ───────────────────────────────────────────────────

    private function encryptionKey(): string
    {
        return $this->resolveKey('encryption_key', 'profiles.identity.v1.encryption');
    }

    private function blindIndexKey(): string
    {
        return $this->resolveKey('blind_index_key', 'profiles.identity.v1.blind-index');
    }

    /**
     * Dedicated configured key when present; otherwise (non-production) a
     * domain-separated HKDF derivation from APP_KEY — a different key than
     * the application key itself, stable across requests.
     */
    private function resolveKey(string $configKey, string $info): string
    {
        $configured = config("profiles.identity.{$configKey}");

        if ($configured !== null && $configured !== '') {
            return $this->parseConfiguredKey((string) $configured);
        }

        // HKDF-SHA256(APP_KEY material, salt=info, info=info) → 32 bytes.
        $ikm = base64_decode((string) config('app.key'), true) ?: (string) config('app.key');
        $salt = substr(hash('sha256', $info, true), 0, 32);

        return hash_hkdf('sha256', $ikm, 32, $info, $salt);
    }

    private function parseConfiguredKey(string $configured): string
    {
        $decoded = base64_decode($configured, true);
        $bytes = $decoded !== false ? $decoded : $configured;

        if (strlen($bytes) >= 32 && ctype_print($bytes) === false && preg_match('/^[0-9a-f]{64}$/i', $configured) !== 1) {
            return substr($bytes, 0, 32);
        }

        // Hex or printable-secret forms are hashed to a stable 32 bytes.
        return substr(hash('sha256', $bytes, true), 0, 32);
    }

    private function stripPrefix(string $payload): string
    {
        if (! $this->isEncrypted($payload)) {
            throw new RuntimeException('The stored value is not vault ciphertext.');
        }

        return substr($payload, strlen(self::PREFIX));
    }
}
