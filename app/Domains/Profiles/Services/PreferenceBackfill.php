<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Services;

use Illuminate\Support\Facades\DB;

/**
 * Backfills client preferences (precursor M9/M13, rebased onto geography):
 *
 * 1. One is_default row per client, derived from the legacy profile
 *    snapshot columns (min/max bedrooms, budget, furnished, currency).
 *    Clients that already carry a default row are skipped (idempotent).
 * 2. The transitional preferred_islands free text parsed onto the SEEDED
 *    islands: exact name match after trim, case-insensitive, comma /
 *    newline / semicolon separated. Unmatched names are REPORTED and stay
 *    untouched in the legacy column — never guessed, never deleted.
 *
 * Prefers the client's default preference row for the pivot; when none
 * exists yet, the row created in step 1 is used.
 *
 * @return array{default_rows: int, islands_matched: int, unmatched: array<int, string>}
 */
final class PreferenceBackfill
{
    /**
     * @return array{default_rows: int, islands_matched: int, unmatched: array<int, string>}
     */
    public function run(): array
    {
        $createdDefaults = 0;
        $matched = 0;
        /** @var array<int, string> $unmatched */
        $unmatched = [];

        $profiles = DB::table('client_profiles')
            ->orderBy('id')
            ->get(['id', 'workspace_id', 'min_bedrooms', 'max_bedrooms', 'max_rent_budget', 'furnished', 'currency', 'preferred_islands']);

        foreach ($profiles as $profile) {
            $defaultRow = DB::table('client_preferences')
                ->where('client_profile_id', $profile->id)
                ->where('is_default', true)
                ->first();

            if ($defaultRow === null) {
                DB::table('client_preferences')->insert([
                    'workspace_id' => $profile->workspace_id,
                    'client_profile_id' => $profile->id,
                    'preference_name' => null,
                    'min_bedrooms' => $profile->min_bedrooms,
                    'max_bedrooms' => $profile->max_bedrooms,
                    'min_budget' => null,
                    'max_budget' => $profile->max_rent_budget,
                    'currency' => $profile->currency ?? 'MVR',
                    'furnished_preference' => $profile->furnished,
                    'preferred_lease_months' => null,
                    'is_default' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $createdDefaults++;
            }

            // Parse the transitional free text onto seeded islands.
            $tokens = array_values(array_filter(array_map(
                static fn (string $token): string => trim($token),
                preg_split('/[,\n;]+/', (string) ($profile->preferred_islands ?? '')) ?: [],
            ), static fn (string $token): bool => $token !== ''));

            foreach ($tokens as $token) {
                $island = DB::table('islands')->whereRaw('LOWER(name) = ?', [mb_strtolower($token)])->first();

                if ($island === null) {
                    $unmatched[] = $token;

                    continue;
                }

                $exists = DB::table('client_preferred_islands')
                    ->where('client_profile_id', $profile->id)
                    ->where('island_id', $island->id)
                    ->exists();

                if (! $exists) {
                    DB::table('client_preferred_islands')->insert([
                        'client_profile_id' => $profile->id,
                        'island_id' => $island->id,
                        'created_at' => now(),
                    ]);
                    $matched++;
                }
            }
        }

        return ['default_rows' => $createdDefaults, 'islands_matched' => $matched, 'unmatched' => $unmatched];
    }
}
