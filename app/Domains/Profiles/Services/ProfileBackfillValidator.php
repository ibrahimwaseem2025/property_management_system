<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Services;

use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The V1–V6 gate for finalize_profiles (precursor M8): every validation
 * must pass before any legacy column is dropped. Each violation aborts
 * with a RuntimeException naming the validation and listing offender
 * samples — the migration fails loudly instead of silently dropping data.
 *
 *  V1  no profile row without a workspace
 *  V2  every registry ciphertext decrypts
 *  V3  every stored id_hash equals the recomputed HMAC
 *  V4  no duplicate (workspace_id, document_type, id_hash)
 *  V5  every profile → registry link is same-workspace (also enforced by
 *      the composite FKs; verified here against data created before the
 *      FKs existed)
 *  V6  every bank_account_number / payout_notes value is encrypted-cast
 *      ciphertext (Crypt-decryptable, per the approved §9 design)
 */
final class ProfileBackfillValidator
{
    private const MAX_REPORTED = 10;

    public function __construct(private readonly IdentityVault $vault) {}

    /**
     * @throws RuntimeException on the first failed validation, with the
     *                          validation id and sample offenders
     */
    public function validate(): void
    {
        $this->validateV1Workspaces();
        $this->validateV2Decryption();
        $this->validateV3Hashes();
        $this->validateV4Duplicates();
        $this->validateV5SameWorkspaceLinks();
        $this->validateV6BankCiphertext();
    }

    // ── V1 ───────────────────────────────────────────────────────────────

    private function validateV1Workspaces(): void
    {
        foreach (['owner_profiles', 'client_profiles'] as $table) {
            $orphans = DB::table($table)->whereNull('workspace_id')->pluck('id');

            if ($orphans->isNotEmpty()) {
                throw new RuntimeException(sprintf(
                    'V1 failed: %d %s row(s) still lack a workspace attribution (sample ids: %s). Resolve the quarantined rows before finalizing — no legacy columns were dropped.',
                    $orphans->count(),
                    $table,
                    $orphans->take(self::MAX_REPORTED)->implode(', '),
                ));
            }
        }
    }

    // ── V2 ───────────────────────────────────────────────────────────────

    private function validateV2Decryption(): void
    {
        $rows = DB::table('identity_registry')->get(['id', 'id_number_encrypted']);
        $broken = [];

        foreach ($rows as $row) {
            try {
                $this->vault->decrypt((string) $row->id_number_encrypted);
            } catch (RuntimeException) {
                $broken[] = $row->id;
            }
        }

        if ($broken !== []) {
            throw new RuntimeException(sprintf(
                'V2 failed: %d identity_registry row(s) cannot be decrypted (sample ids: %s).',
                count($broken),
                implode(', ', array_slice($broken, 0, self::MAX_REPORTED)),
            ));
        }
    }

    // ── V3 ───────────────────────────────────────────────────────────────

    private function validateV3Hashes(): void
    {
        $rows = DB::table('identity_registry')->get(['id', 'document_type', 'id_number_encrypted', 'id_hash']);
        $mismatched = [];

        foreach ($rows as $row) {
            try {
                $plaintext = $this->vault->decrypt((string) $row->id_number_encrypted);
            } catch (RuntimeException) {
                continue; // already reported by V2
            }

            if (! hash_equals((string) $row->id_hash, $this->vault->blindHash((string) $row->document_type, $plaintext))) {
                $mismatched[] = $row->id;
            }
        }

        if ($mismatched !== []) {
            throw new RuntimeException(sprintf(
                'V3 failed: %d identity_registry row(s) have a stored id_hash that does not match the recomputed HMAC (sample ids: %s).',
                count($mismatched),
                implode(', ', array_slice($mismatched, 0, self::MAX_REPORTED)),
            ));
        }
    }

    // ── V4 ───────────────────────────────────────────────────────────────

    private function validateV4Duplicates(): void
    {
        $duplicates = DB::table('identity_registry')
            ->selectRaw('workspace_id, document_type, id_hash, COUNT(*) as c')
            ->groupBy('workspace_id', 'document_type', 'id_hash')
            // A bare SELECT alias is not usable in HAVING on PostgreSQL (42703);
            // the aggregate must be repeated there.
            ->havingRaw('COUNT(*) > ?', [1])
            ->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'V4 failed: %d duplicate (workspace_id, document_type, id_hash) group(s) found in identity_registry.',
                $duplicates->count(),
            ));
        }
    }

    // ── V5 ───────────────────────────────────────────────────────────────

    private function validateV5SameWorkspaceLinks(): void
    {
        foreach (['owner_profiles' => OwnerProfile::class, 'client_profiles' => ClientProfile::class] as $table => $model) {
            $cross = DB::table($table.' as p')
                ->join('identity_registry as i', 'i.id', '=', 'p.identity_registry_id')
                ->whereColumn('i.workspace_id', '!=', 'p.workspace_id')
                ->pluck('p.id');

            if ($cross->isNotEmpty()) {
                throw new RuntimeException(sprintf(
                    'V5 failed: %d %s row(s) link an identity_registry row of another workspace (sample ids: %s).',
                    $cross->count(),
                    $table,
                    $cross->take(self::MAX_REPORTED)->implode(', '),
                ));
            }
        }
    }

    // ── V6 ───────────────────────────────────────────────────────────────

    private function validateV6BankCiphertext(): void
    {
        $rows = DB::table('owner_profiles')->get(['id', 'bank_account_number', 'payout_notes']);
        $plaintext = [];

        foreach ($rows as $row) {
            foreach (['bank_account_number', 'payout_notes'] as $column) {
                $value = $row->{$column};

                // Bank values are encrypted-cast columns (AD-02 §9): they
                // must decrypt with the application's Crypt (not the vault).
                if (is_string($value) && $value !== '') {
                    try {
                        Crypt::decryptString($value);
                    } catch (\Throwable) {
                        $plaintext[] = $row->id;
                        break;
                    }
                }
            }
        }

        if ($plaintext !== []) {
            throw new RuntimeException(sprintf(
                'V6 failed: %d owner_profiles row(s) still hold plaintext bank values (sample ids: %s). Run the identity backfill first.',
                count($plaintext),
                implode(', ', array_slice($plaintext, 0, self::MAX_REPORTED)),
            ));
        }
    }
}
