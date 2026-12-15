<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyListing>
 */
class PropertyListingFactory extends Factory
{
    /** @var class-string<PropertyListing> */
    protected $model = PropertyListing::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // `property_unit_id` is resolved in configure(): a fresh
            // property+unit stack anchored to the FINAL workspace (caller-
            // pinned via forUnit/inWorkspace or fresh), so the (workspace_id,
            // property_id / property_unit_id / branch_id) composite FKs can
            // never mismatch — the same rule the raw-insert tests prove the
            // DB enforces. Same kit pattern as PropertyFactory (branch).
            'listing_reference' => 'LST-XX-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'title' => fake()->randomElement([
                'Sea-facing 2-bedroom apartment',
                'Modern furnished flat near the ferry route',
                'Quiet 3-bedroom residence',
                'Renovated 1-bedroom city studio',
            ]),
            'description' => fake()->boolean(60) ? fake()->paragraph() : null,
            'monthly_rent' => fake()->randomElement(['8500.00', '12500.00', '15000.00', '22000.00', '28000.00']),
            'currency_code' => 'MVR',
            'minimum_lease_months' => fake()->boolean(70) ? fake()->randomElement([6, 12]) : null,
            'maximum_lease_months' => fake()->boolean(50) ? fake()->randomElement([24, 36]) : null,
            'available_from' => fake()->boolean(80) ? now()->toDateString() : null,
            // Statuses are NOT fillable (the lifecycle/lease service write
            // them) — factories set them directly (unguarded) so a made
            // instance always carries the approved defaults, exactly like a
            // freshly inserted row would.
            'publication_status' => 'draft',
            'availability_status' => 'available',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PropertyListing $listing): void {
            $attributes = $listing->getAttributes();

            if (! array_key_exists('property_unit_id', $attributes)) {
                // Fresh stack anchored to the FINAL workspace: the caller-
                // pinned one (inWorkspace) or the one the fresh chain makes.
                $pinnedWorkspace = array_key_exists('workspace_id', $attributes) ? $listing->workspace_id : null;

                $property = Property::factory()->createOne(
                    $pinnedWorkspace !== null ? ['workspace_id' => $pinnedWorkspace] : [],
                );
                $unit = PropertyUnit::factory()->createOne([
                    'workspace_id' => $property->workspace_id,
                    'property_id' => $property->id,
                ]);

                $listing->workspace_id = $property->workspace_id;
                $listing->property_id = $property->id;
                $listing->property_unit_id = $unit->id;
            } else {
                // Caller pinned the unit (forUnit / explicit id) — everything
                // hangs off it.
                if (! array_key_exists('workspace_id', $attributes)) {
                    $listing->workspace_id = $listing->unit->workspace_id;
                }
                if (! array_key_exists('property_id', $attributes)) {
                    $listing->property_id = $listing->unit->property_id;
                }
            }

            if (! array_key_exists('branch_id', $listing->getAttributes())) {
                // withTrashed: the factory also wires listings for gate tests
                // whose parent property/unit/profile was soft-deleted on
                // purpose — resolution must not die on the scope.
                $listing->branch_id = $listing->unit->property()->withTrashed()->first()?->branch_id;
            }
            if (! array_key_exists('owner_profile_id', $listing->getAttributes())) {
                $listing->owner_profile_id = $this->currentOwnerFor($listing)
                    ?? OwnerProfile::factory()->active()->createOne([
                        'workspace_id' => $listing->workspace_id,
                    ])->id;
            }
            if (! array_key_exists('created_by_user_id', $listing->getAttributes())) {
                $listing->created_by_user_id = User::factory()->createOne()->id;
            }
        });
    }

    /**
     * The listing's owner defaults to the property's CURRENT owner (the
     * open-ended ownership row), falling back to any ownership row — the
     * "current owner at listing time" per the approved schema.
     */
    private function currentOwnerFor(PropertyListing $listing): ?int
    {
        $today = now()->toDateString();

        $ownership = PropertyOwnership::query()
            ->where('workspace_id', $listing->workspace_id)
            ->where('property_id', $listing->property_id)
            ->orderByRaw('CASE WHEN valid_until IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN valid_from <= ? THEN 0 ELSE 1 END', [$today])
            ->orderByDesc('valid_from')
            ->first();

        return $ownership?->owner_profile_id;
    }

    /**
     * Pin the whole FK set to ONE unit (and its workspace/property/branch —
     * the composite-FK safety the tests and the seeder rely on).
     */
    public function forUnit(PropertyUnit $unit): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $unit->workspace_id,
            'property_id' => $unit->property_id,
            'property_unit_id' => $unit->id,
        ]);
    }

    /**
     * Pin to an existing workspace (keeps the composite FKs consistent).
     */
    public function inWorkspace($workspace): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $workspace instanceof Workspace ? $workspace->id : $workspace,
        ]);
    }

    // ── Publication-axis states (factories bypass mass-assignment; the
    // runtime write path is ListingLifecycle's alone) ────────────────────────

    public function published(): static
    {
        return $this->state(fn (): array => [
            'publication_status' => 'published',
            'published_at' => now(),
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (): array => ['publication_status' => 'suspended']);
    }

    public function withdrawn(): static
    {
        return $this->state(fn (): array => ['publication_status' => 'withdrawn']);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['publication_status' => 'expired']);
    }

    public function expiringAt($moment): static
    {
        return $this->state(fn (): array => ['expires_at' => $moment]);
    }

    // ── Availability-axis states (R4 stamps reserved, R6 rented/available;
    // these exist for dataset + search tests) ────────────────────────────────

    public function reserved(): static
    {
        return $this->state(fn (): array => ['availability_status' => 'reserved']);
    }

    public function rented(): static
    {
        return $this->state(fn (): array => ['availability_status' => 'rented']);
    }

    public function underMaintenance(): static
    {
        return $this->state(fn (): array => ['availability_status' => 'under_maintenance']);
    }

    public function unavailable(): static
    {
        return $this->state(fn (): array => ['availability_status' => 'unavailable']);
    }
}
