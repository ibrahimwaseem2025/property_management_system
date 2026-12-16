<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Services;

use App\Domains\Acquisition\Enums\MatchRunStatus;
use App\Domains\Acquisition\Enums\MatchRunTrigger;
use App\Domains\Acquisition\Exceptions\MatchmakerBlocked;
use App\Domains\Acquisition\Models\MatchRun;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Geography\Models\Island;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use Illuminate\Support\Collection;
use Throwable;

/**
 * MatchmakerService — the preference-driven recommendation engine (Phase
 * R4, FINAL-INTEGRATED-SCHEMA §2.5.3–2.5.4).
 *
 * THE CRITERIA LOCKDOWN (BR-15): the engine reads ONLY
 * ClientPreference::matchingCriteria() — rent band, bedrooms, island /
 * local-area and furnished preferences, lease length. The demographic
 * profile fields are never referenced here; the criteria shape test and
 * the fixture test keep it that way.
 *
 * THE WRITE CONTRACT: the service writes the run header and the match rows
 * and NOTHING else — listings and units come out byte-identical (tested).
 * `converted` is never written here; the lease service (R6) owns it.
 *
 * MATCH SEMANTICS: hard filters (rent within budget, bedrooms within the
 * band, currency alignment) decide WHETHER a candidate becomes a match;
 * soft criteria weight the 0–100 score and populate the structured reason
 * entries ({criterion, verdict, detail}). One LIVE row per (listing,
 * client) — a rerun refreshes score/reason/run reference and PRESERVES the
 * follow-up status of an already-contacted/dismissed row.
 */
class MatchmakerService
{
    /** Number of decimal places on the score (schema: decimal(5,2)). */
    private const SCORE_PRECISION = 2;

    /**
     * Run the engine for one client. Creates the header, evaluates, writes
     * matches, completes the header — or fails it and rethrows.
     *
     * @throws MatchmakerBlocked when the client is not matchable (BR-17)
     * @throws Throwable evaluation failure (run marked failed, then rethrown)
     */
    public function run(ClientProfile $client, MatchRunTrigger $trigger, ?User $staff = null, ?ClientPreference $preference = null): MatchRun
    {
        $preference ??= $this->defaultPreference($client);
        $this->assertMatchable($client, $preference);

        $run = MatchRun::query()->create([
            'workspace_id' => $client->workspace_id,
            'client_profile_id' => $client->id,
            'client_preference_id' => $preference?->id,
            'trigger' => $trigger->value,
            'status' => MatchRunStatus::Running->value,
            'candidates_evaluated' => 0,
            'matches_created' => 0,
            'generated_at' => now(),
            'generated_by_user_id' => $staff?->id,
        ]);

        try {
            [$evaluated, $created] = $this->evaluateCandidates($client, $preference, $run);

            $run->forceFill([
                'status' => MatchRunStatus::Completed->value,
                'candidates_evaluated' => $evaluated,
                'matches_created' => $created,
            ])->save();

            return $run->refresh();
        } catch (Throwable $exception) {
            $run->forceFill(['status' => MatchRunStatus::Failed->value])->save();

            throw $exception;
        }
    }

    /**
     * The evaluation core (mock seam for the failure-state test).
     *
     * @return array{0: int, 1: int} [candidates_evaluated, matches_created]
     */
    protected function evaluateCandidates(ClientProfile $client, ClientPreference $preference, MatchRun $run): array
    {
        $criteria = $preference->matchingCriteria();

        $candidates = PropertyListing::query()
            ->where('workspace_id', $client->workspace_id)
            ->searchable()
            ->with(['unit', 'property'])
            ->get();

        $created = 0;
        $evaluated = 0;

        foreach ($candidates as $listing) {
            $verdict = $this->scoreListing($listing, $criteria);
            $evaluated++;

            if ($verdict === null) {
                continue; // hard-filtered out
            }

            [$score, $reasons] = $verdict;

            // One LIVE recommendation per (listing, client): refresh in
            // place. The follow-up status of an already-contacted or
            // dismissed row is preserved.
            $existing = PropertyMatch::query()
                ->where('listing_id', $listing->id)
                ->where('client_profile_id', $client->id)
                ->first();

            if ($existing !== null) {
                $existing->forceFill([
                    'match_run_id' => $run->id,
                    'client_preference_id' => $preference->id,
                    'match_score' => $score,
                    'match_reason' => $reasons,
                    'generated_at' => now(),
                ])->save();
            } else {
                PropertyMatch::query()->create([
                    'workspace_id' => $client->workspace_id,
                    'match_run_id' => $run->id,
                    'client_profile_id' => $client->id,
                    'client_preference_id' => $preference->id,
                    'listing_id' => $listing->id,
                    'property_unit_id' => $listing->property_unit_id,
                    'match_score' => $score,
                    'match_reason' => $reasons,
                    'match_source' => 'matchmaker',
                    'status' => 'suggested',
                    'generated_at' => now(),
                ]);
            }

            $created++;
        }

        return [$evaluated, $created];
    }

    /**
     * Score one candidate against the preference criteria. NULL = the
     * hard filter refuses the candidate; otherwise [score, reasons].
     *
     * @param  array<string, mixed>  $criteria
     * @return array{0: float, 1: list<array{criterion: string, verdict: string, detail: string}>}|null
     */
    protected function scoreListing(PropertyListing $listing, array $criteria): ?array
    {
        $weights = (array) config('acquisition.matchmaker.weights', [
            'rent' => 30, 'bedrooms' => 25, 'island' => 15,
            'local_area' => 10, 'furnished' => 10, 'lease_months' => 10,
        ]);

        $rent = (float) $listing->monthly_rent;
        $maxBudget = isset($criteria['max_budget']) ? (float) $criteria['max_budget'] : null;
        $minBudget = isset($criteria['min_budget']) ? (float) $criteria['min_budget'] : null;
        $bedrooms = (int) $listing->unit->bedrooms;
        $minBedrooms = $criteria['min_bedrooms'] !== null ? (int) $criteria['min_bedrooms'] : null;
        $maxBedrooms = $criteria['max_bedrooms'] !== null ? (int) $criteria['max_bedrooms'] : null;

        $reasons = [];
        $earned = 0.0;
        $possible = 0.0;

        // ── Hard filter: currency alignment ──────────────────────────────
        $preferenceCurrency = $criteria['currency'] ?? null;
        if ($preferenceCurrency !== null && $preferenceCurrency !== $listing->currency_code) {
            return null;
        }

        // ── Hard filter + scored component: rent ─────────────────────────
        if ($maxBudget !== null && $rent > $maxBudget) {
            return null; // above budget — never a match
        }

        $possible += $weights['rent'];
        if ($minBudget !== null && $rent < $minBudget) {
            $earned += $weights['rent'] * 0.5; // below the stated band — partial
            $reasons[] = ['criterion' => 'rent', 'verdict' => 'partial', 'detail' => sprintf('%.2f MVR is below the %.2f minimum budget', $rent, $minBudget)];
        } else {
            $earned += $weights['rent'];
            $reasons[] = ['criterion' => 'rent', 'verdict' => 'met', 'detail' => sprintf('%.2f MVR is within budget', $rent)];
        }

        // ── Hard filter + scored component: bedrooms ─────────────────────
        if ($minBedrooms !== null && $bedrooms < $minBedrooms) {
            return null;
        }
        if ($maxBedrooms !== null && $bedrooms > $maxBedrooms) {
            return null;
        }

        $possible += $weights['bedrooms'];
        $earned += $weights['bedrooms'];
        $reasons[] = ['criterion' => 'bedrooms', 'verdict' => 'met', 'detail' => sprintf('%d bedrooms is within the preferred band', $bedrooms)];

        // ── Soft: island preference ──────────────────────────────────────
        $possible += $weights['island'];
        $islandIds = $criteria['preferred_island_ids'] instanceof Collection ? $criteria['preferred_island_ids'] : collect($criteria['preferred_island_ids'] ?? []);
        if ($islandIds->isEmpty()) {
            $earned += $weights['island'] * 0.5;
            $reasons[] = ['criterion' => 'island', 'verdict' => 'partial', 'detail' => 'no island preference stated'];
        } elseif ($islandIds->contains($listing->property->island_id)) {
            $earned += $weights['island'];
            $reasons[] = ['criterion' => 'island', 'verdict' => 'met', 'detail' => 'on a preferred island'];
        } else {
            $reasons[] = ['criterion' => 'island', 'verdict' => 'unmet', 'detail' => 'outside the preferred islands'];
        }

        // ── Soft: local area preference ──────────────────────────────────
        $possible += $weights['local_area'];
        $areaIds = $criteria['preferred_local_area_ids'] instanceof Collection ? $criteria['preferred_local_area_ids'] : collect($criteria['preferred_local_area_ids'] ?? []);
        if ($areaIds->isEmpty()) {
            $earned += $weights['local_area'] * 0.5;
            $reasons[] = ['criterion' => 'local_area', 'verdict' => 'partial', 'detail' => 'no area preference stated'];
        } elseif ($listing->property->local_area_id !== null && $areaIds->contains($listing->property->local_area_id)) {
            $earned += $weights['local_area'];
            $reasons[] = ['criterion' => 'local_area', 'verdict' => 'met', 'detail' => 'in a preferred area'];
        } else {
            $reasons[] = ['criterion' => 'local_area', 'verdict' => 'unmet', 'detail' => 'outside the preferred areas'];
        }

        // ── Soft: furnished preference ───────────────────────────────────
        $possible += $weights['furnished'];
        $wanted = $criteria['furnished_preference'] ?? 'any';
        $unitFurnished = $listing->unit->furnished_status->value;
        if ($wanted === 'any') {
            $earned += $weights['furnished'];
            $reasons[] = ['criterion' => 'furnished', 'verdict' => 'met', 'detail' => 'any furnishing accepted'];
        } elseif ($unitFurnished === $wanted) {
            $earned += $weights['furnished'];
            $reasons[] = ['criterion' => 'furnished', 'verdict' => 'met', 'detail' => sprintf('unit is %s as preferred', (string) $unitFurnished)];
        } else {
            $reasons[] = ['criterion' => 'furnished', 'verdict' => 'unmet', 'detail' => sprintf('unit is %s, preference is %s', (string) $unitFurnished, (string) $wanted)];
        }

        // ── Soft: lease length preference ────────────────────────────────
        $possible += $weights['lease_months'];
        $preferredMonths = $criteria['preferred_lease_months'];
        $listingMin = $listing->minimum_lease_months;
        if ($preferredMonths === null) {
            $earned += $weights['lease_months'] * 0.5;
            $reasons[] = ['criterion' => 'lease_months', 'verdict' => 'partial', 'detail' => 'no lease length preference stated'];
        } elseif ($listingMin === null || $listingMin <= $preferredMonths) {
            $earned += $weights['lease_months'];
            $reasons[] = ['criterion' => 'lease_months', 'verdict' => 'met', 'detail' => 'minimum lease term compatible'];
        } else {
            $reasons[] = ['criterion' => 'lease_months', 'verdict' => 'unmet', 'detail' => sprintf('listing requires at least %d months', (int) $listingMin)];
        }

        $score = $possible > 0
            ? round($earned / $possible * 100, self::SCORE_PRECISION)
            : 0.0;

        return [$score, $reasons];
    }

    /**
     * BR-17: a client is matchable only when the profile is `active`, the
     * phone is verified, and the default preference carries a max budget.
     */
    protected function assertMatchable(ClientProfile $client, ?ClientPreference $preference): void
    {
        if (! $client->isActive()) {
            throw new MatchmakerBlocked('The client profile is not active; matching is blocked (BR-17).');
        }

        if ($client->phone_verified_at === null) {
            throw new MatchmakerBlocked('The client phone is not verified; matching is blocked (BR-17).');
        }

        if ($preference === null || $preference->max_budget === null) {
            throw new MatchmakerBlocked('The client has no default preference with a max budget; matching is blocked (BR-17).');
        }
    }

    private function defaultPreference(ClientProfile $client): ?ClientPreference
    {
        return $client->defaultPreference();
    }
}
