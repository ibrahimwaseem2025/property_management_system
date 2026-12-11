<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Services;

use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Backfills the identity registry from legacy profile identity columns
 * (precursor M7) and encrypts the plaintext bank fields in place.
 *
 * Two behaviours:
 *  1. Legacy identity scan (guarded by Schema::hasColumn — the legacy
 *     id_type/id_number columns only exist between augment and finalize; on
 *     the final schema the scan is a no-op): for each profile with identity
 *     data, normalise → HMAC → transactional find-or-create the registry
 *     row in the profile's OWN workspace → encrypt → link. An owner and a
 *     client profile of the same person resolve to the SAME row (AD-05).
 *     Profiles without a workspace (quarantined by M6) are skipped and
 *     reported — never guessed.
 *  2. Bank-field encryption (idempotent, always available): plaintext
 *     bank_account_number / payout_notes values are encrypted in place
 *     with the Laravel encrypted-cast format (Crypt::encryptString) so
 *     the model casts keep working unchanged after the backfill. Values
 *     that already decrypt are never re-encrypted.
 *
 * @return array{
 *     legacy_columns_present: bool,
 *     linked: int,
 *     bank_fields_encrypted: int,
 *     skipped: array<int, int>,
 * }
 */
final class IdentityBackfill
{
    public function __construct(private readonly IdentityVault $vault) {}

    /**
     * @return array{legacy_columns_present: bool, linked: int, bank_fields_encrypted: int, skipped: array<int, int>}
     */
    public function run(): array
    {
        $linked = 0;
        $encrypted = 0;
        /** @var array<int, int> $skipped */
        $skipped = [];

        $legacyPresent = Schema::hasColumn('owner_profiles', 'id_number')
            && Schema::hasColumn('owner_profiles', 'id_type');

        if ($legacyPresent) {
            $legacyReport = $this->linkFromLegacyColumns();
            $linked = $legacyReport['linked'];
            $skipped = $legacyReport['skipped'];
        }

        $encrypted = $this->encryptBankFields();

        return [
            'legacy_columns_present' => $legacyPresent,
            'linked' => $linked,
            'bank_fields_encrypted' => $encrypted,
            'skipped' => $skipped,
        ];
    }

    /**
     * Reverse of the backfill: unlink profiles, drop registry rows created
     * by it, decrypt bank values back to plaintext. Recoverable by design.
     */
    public function reverse(): void
    {
        OwnerProfile::query()->withoutGlobalScopes()->update(['identity_registry_id' => null]);
        ClientProfile::query()->withoutGlobalScopes()->update(['identity_registry_id' => null]);
        DB::table('identity_registry')->delete();

        // Decrypt the bank columns that carry encrypted-cast ciphertext.
        $rows = DB::table('owner_profiles')
            ->whereNotNull('bank_account_number')
            ->get(['id', 'bank_account_number', 'payout_notes']);

        foreach ($rows as $row) {
            $update = [];
            if (is_string($row->bank_account_number) && $this->isCastEncrypted($row->bank_account_number)) {
                $update['bank_account_number'] = Crypt::decryptString($row->bank_account_number);
            }
            if (is_string($row->payout_notes) && $this->isCastEncrypted($row->payout_notes)) {
                $update['payout_notes'] = Crypt::decryptString($row->payout_notes);
            }

            if ($update !== []) {
                DB::table('owner_profiles')->where('id', $row->id)->update($update);
            }
        }
    }

    /**
     * The encrypted-cast payload marker: Laravel stores base64(json) —
     * anything that decrypts as cast ciphertext is already encrypted;
     * anything else is treated as plaintext (V6 catches leftovers).
     */
    private function isCastEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{linked: int, skipped: array<int, int>}
     */
    private function linkFromLegacyColumns(): array
    {
        $linked = 0;
        /** @var array<int, int> $skipped */
        $skipped = [];

        // Only owner profiles carried legacy identity columns (the Phase 2
        // client table never had them): clients link through the same
        // registry later via the write-through path.
        $rows = DB::table('owner_profiles')
            ->whereNotNull('id_number')
            ->whereNull('identity_registry_id')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            if ($row->workspace_id === null) {
                // Quarantined by M6: a registry row needs a workspace;
                // linking cross-workspace is forbidden. Report, skip.
                $skipped[] = $row->id;

                continue;
            }

            $documentType = (string) ($row->id_type ?? 'national_id');

            $registry = $this->vault->findOrCreate(
                (int) $row->workspace_id,
                $documentType,
                (string) $row->id_number,
                [
                    'expires_at' => $row->id_expiry_date ?? null,
                ],
            );

            DB::table('owner_profiles')->where('id', $row->id)->update([
                'identity_registry_id' => $registry->id,
                'updated_at' => now(),
            ]);

            $linked++;
        }

        return ['linked' => $linked, 'skipped' => $skipped];
    }

    private function encryptBankFields(): int
    {
        $encrypted = 0;

        $rows = DB::table('owner_profiles')
            ->where(function ($query): void {
                $query->whereNotNull('bank_account_number')->orWhereNotNull('payout_notes');
            })
            ->get(['id', 'bank_account_number', 'payout_notes']);

        foreach ($rows as $row) {
            $update = [];

            if (is_string($row->bank_account_number) && ! $this->isCastEncrypted($row->bank_account_number)) {
                $update['bank_account_number'] = Crypt::encryptString($row->bank_account_number);
            }

            if (is_string($row->payout_notes) && $row->payout_notes !== '' && ! $this->isCastEncrypted($row->payout_notes)) {
                $update['payout_notes'] = Crypt::encryptString($row->payout_notes);
            }

            if ($update !== []) {
                DB::table('owner_profiles')->where('id', $row->id)->update($update);
                $encrypted += count($update);
            }
        }

        if ($encrypted > 0) {
            Log::info('identity-backfill: encrypted bank fields in place', ['count' => $encrypted]);
        }

        return $encrypted;
    }
}
