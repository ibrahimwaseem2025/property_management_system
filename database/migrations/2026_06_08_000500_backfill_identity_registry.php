<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\IdentityBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Backfill the identity registry (precursor M7) — data migration.
 *
 * For every profile that still carries legacy identity data:
 *  normalise → HMAC → transactional find-or-create of the registry row in
 *  the profile's OWN workspace → encrypt → link. Also encrypts the existing
 *  plaintext bank_account_number / payout_notes in place (the columns were
 *  widened by the augment migrations for exactly this).
 *
 * Profiles without a workspace (quarantined by the previous migration) are
 * skipped and reported — never guessed; they block finalize via V1.
 *
 * Idempotent: linked profiles are skipped, bank values already carrying the
 * vault format are never re-encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(IdentityBackfill::class)->run();

        foreach ($report['skipped'] as $profileId) {
            Log::warning('identity-backfill: skipped profile without workspace attribution', [
                'profile_id' => $profileId,
            ]);
        }
    }

    public function down(): void
    {
        // Data migration, recoverable by design: unlink profiles, remove the
        // registry rows created from the backfill, decrypt bank values back.
        app(IdentityBackfill::class)->reverse();
    }
};
