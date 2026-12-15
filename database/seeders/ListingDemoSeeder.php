<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Listings\Enums\ListingAvailabilityStatus;
use App\Domains\Listings\Enums\ListingPublicationStatus;
use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Listings\Services\ListingLifecycle;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Models\WorkspaceSequence;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * ListingDemoSeeder — the Phase R3 slice of the integrated development
 * dataset (IMPLEMENTATION-ROADMAP §R3): the client-visible offer layer over
 * PropertyDemoSeeder's approved property foundation.
 *
 *   published/available: the single-unit Malé 2BR apartment ("Reef View
 *                        Flat" unit A-1) — the full publication walk through
 *                        the REAL ListingLifecycle (gate: active property,
 *                        active unit, current ownership, active owner)
 *   reserved:            the Hulhumalé building's unit A-1 ("Lotus Court")
 *                        — published, then stamped `reserved` with a
 *                        documented history row (the R4 ApplicationLifecycle
 *                        owns the real reservation path; deviation R3-D6)
 *
 * One listing per unit. Every row respects workspace/branch boundaries and
 * the reference-allocation scheme (LST-ML-00001 / LST-HM-00002 — the branch
 * segment differs, the workspace-wide counter does not). Idempotent:
 * guarded by the per-unit natural key + status-driven advances.
 * Prerequisites: Workspace / Role / Geography / Branch / Coverage /
 * PropertyType / ProfileDemo / PropertyDemo seeders.
 */
class ListingDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping ListingDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        // The publisher: the branch manager (publish listings is
        // manager-level per the R3 access matrix).
        $manager = User::query()->where('email', 'manager@example.test')->first()
            ?? User::query()->whereHas('roles', fn ($q) => $q->where('name', 'Branch Manager'))->first();
        if ($manager === null) {
            $this->command->warn('Manager user missing; skipping ListingDemoSeeder.');

            return;
        }

        // The offer holder: the active owner profile (owner A, whose current
        // ownership backs both properties — the publish gate demands it).
        $ownerAProfile = OwnerProfile::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();
        if ($ownerAProfile === null) {
            $this->command->warn('No active owner profile found; skipping ListingDemoSeeder. Run ProfileDemoSeeder first.');

            return;
        }

        $lifecycle = app(ListingLifecycle::class);

        // ── 1. PUBLISHED + AVAILABLE: the Malé 2BR apartment ────────────
        $maleApartment = Property::query()
            ->where('workspace_id', $workspace->id)
            ->where('name', 'Reef View Flat')
            ->first();

        if ($maleApartment instanceof Property) {
            $this->publishOffer(
                $lifecycle,
                $workspace,
                $maleApartment,
                'A-1',
                $ownerAProfile,
                $manager,
                title: 'Sea-facing 2-bedroom apartment in Malé',
                description: 'Semi-furnished second-floor flat, sea-facing side, walking distance to the ferry terminal.',
                monthlyRent: '12500.00',
            );
        }

        // ── 2. RESERVED: the Hulhumalé building's unit A-1 ───────────────
        $building = Property::query()
            ->where('workspace_id', $workspace->id)
            ->where('name', 'Lotus Court')
            ->first();

        if ($building instanceof Property) {
            $listing = $this->publishOffer(
                $lifecycle,
                $workspace,
                $building,
                'A-1',
                $ownerAProfile,
                $manager,
                title: '2-bedroom apartment in Lotus Court, Hulhumalé',
                description: 'Unfurnished first-floor unit in the three-unit building; parking available.',
                monthlyRent: '15000.00',
            );

            if ($listing instanceof PropertyListing) {
                $this->markReserved($listing, $manager);
            }
        }

        // Keep the listing counter aligned with reality even when the
        // dataset was partially seeded before (gaps acceptable).
        $listingCount = PropertyListing::query()
            ->withoutGlobalScope('workspace')
            ->where('workspace_id', $workspace->id)
            ->count();
        if ($listingCount > 0) {
            $sequence = WorkspaceSequence::query()
                ->withoutGlobalScope('workspace')
                ->firstOrCreate(
                    ['workspace_id' => $workspace->id, 'sequence_type' => SequenceType::Listing->value],
                    ['prefix' => 'LST-ML-', 'current_value' => 0],
                );
            if ($sequence->current_value < $listingCount) {
                $sequence->forceFill(['current_value' => $listingCount])->save();
            }
        }
    }

    /**
     * One listing per unit: create the draft (reference allocated) and
     * drive it through the REAL publication lifecycle; on re-seed advance
     * only the statuses it has not reached yet (idempotent).
     */
    private function publishOffer(
        ListingLifecycle $lifecycle,
        Workspace $workspace,
        Property $property,
        string $unitCode,
        OwnerProfile $ownerProfile,
        User $manager,
        string $title,
        string $description,
        string $monthlyRent,
    ): ?PropertyListing {
        $unit = PropertyUnit::query()
            ->where('workspace_id', $workspace->id)
            ->where('property_id', $property->id)
            ->where('unit_code', $unitCode)
            ->first();

        if ($unit === null) {
            $this->command->warn("ListingDemoSeeder: unit {$unitCode} missing on {$property->property_code}; skipped.");

            return null;
        }

        $listing = PropertyListing::query()
            ->withoutGlobalScope('workspace')
            ->where('workspace_id', $workspace->id)
            ->where('property_unit_id', $unit->id)
            ->first();

        if ($listing === null) {
            try {
                $allocated = $lifecycle->allocateReference($workspace, $property->branch);

                // Statuses are not fillable (system-owned columns): the row
                // lands on the DB defaults — refresh so the instance reads
                // them before the status-driven advance below.
                $listing = PropertyListing::create([
                    'workspace_id' => $workspace->id,
                    'property_id' => $property->id,
                    'property_unit_id' => $unit->id,
                    'owner_profile_id' => $ownerProfile->id,
                    'branch_id' => $property->branch_id,
                    'listing_reference' => $allocated->reference,
                    'title' => $title,
                    'description' => $description,
                    'monthly_rent' => $monthlyRent,
                    'currency_code' => 'MVR',
                    'minimum_lease_months' => 12,
                    'available_from' => now()->toDateString(),
                    'created_by_user_id' => $manager->id,
                ])->refresh();
            } catch (\Throwable $exception) {
                // A dataset must never break seeding.
                $this->command->warn("ListingDemoSeeder: draft skipped for unit {$unitCode}: {$exception->getMessage()}");

                return null;
            }
        }

        // Status-driven advance: only an unfinished draft still needs the
        // publication walk (the gate re-checks everything each round).
        try {
            if ($listing->publication_status === ListingPublicationStatus::Draft) {
                $lifecycle->publish($listing, $manager);
            }
        } catch (\Throwable $exception) {
            $this->command->warn("ListingDemoSeeder: publish skipped for listing {$listing->listing_reference}: {$exception->getMessage()}");

            return $listing;
        }

        return $listing;
    }

    /**
     * Stamp the offer `reserved` and document the availability transition
     * in the history. The R4 ApplicationLifecycle owns the real path
     * (application review approval); the demo dataset records the decision
     * so the state and the history never disagree (R3-D6).
     */
    private function markReserved(PropertyListing $listing, User $manager): void
    {
        if ($listing->availability_status !== ListingAvailabilityStatus::Available) {
            return; // already reserved (or beyond) — idempotent re-seed
        }

        $from = $listing->availability_status;
        $listing->forceFill(['availability_status' => ListingAvailabilityStatus::Reserved])->save();

        ListingStatusHistory::create([
            'workspace_id' => $listing->workspace_id,
            'listing_id' => $listing->id,
            'old_status' => $from->value,
            'new_status' => ListingAvailabilityStatus::Reserved->value,
            'changed_by_user_id' => $manager->id,
            'reason' => 'Reserved for an approved application (demo dataset; the R4 ApplicationLifecycle owns this walk)',
        ]);
    }
}
