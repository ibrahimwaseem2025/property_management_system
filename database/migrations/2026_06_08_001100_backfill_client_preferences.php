<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\PreferenceBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Backfill client preferences (precursor M9/M13, rebased onto geography) —
 * data migration.
 *
 * Creates the is_default preference row for every client from the legacy
 * snapshot columns (min/max bedrooms, budget, furnished, currency) and
 * parses the transitional preferred_islands free text onto the seeded
 * islands (exact name match, case-insensitive). Unmatched names stay in the
 * legacy column and are reported — never guessed, never deleted.
 *
 * Runs as a migration (so a fresh migrate produces the invariant) and is
 * re-invocable as a service (PreferenceBackfill::run()) — idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(PreferenceBackfill::class)->run();

        if ($report['unmatched'] !== []) {
            Log::warning('preference-backfill: unmatched preferred_islands tokens', [
                'tokens' => $report['unmatched'],
            ]);
        }
    }

    public function down(): void
    {
        // Data migration: remove the default rows and their island links.
        // Named saved searches (is_default = false) are user data and stay.
        DB::table('client_preferred_islands')->delete();
        DB::table('client_preferences')->where('is_default', true)->delete();
    }
};
