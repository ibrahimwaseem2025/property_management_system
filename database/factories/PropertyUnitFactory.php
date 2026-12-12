<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyUnit>
 */
class PropertyUnitFactory extends Factory
{
    /** @var class-string<PropertyUnit> */
    protected $model = PropertyUnit::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // `workspace_id` is resolved to the parent property's workspace
            // (the composite FK (workspace_id, property_id) →
            // properties(workspace_id, id) rejects a mismatched pair) — see
            // configure(). Same kit pattern as BranchServiceAreaFactory.
            'property_id' => Property::factory(),
            'unit_code' => fake()->randomElement(['A-1', 'A-2', 'B-1', 'GF', 'PH']),
            'floor_number' => fake()->boolean(80) ? fake()->numberBetween(0, 10) : null,
            'bedrooms' => fake()->numberBetween(1, 5),
            'bathrooms' => fake()->randomElement([1, 1.5, 2, 2.5, 3]),
            'area_sqm' => fake()->boolean(80) ? fake()->randomFloat(2, 35, 220) : null,
            'furnished_status' => fake()->randomElement(['unfurnished', 'semi_furnished', 'furnished']),
            'operational_status' => 'active',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PropertyUnit $unit): void {
            // Only fill workspace_id when the caller did not supply one —
            // the composite FK rejects rows whose workspace doesn't match
            // the parent property's.
            if (! array_key_exists('workspace_id', $unit->getAttributes())) {
                $unit->workspace_id = $unit->property->workspace_id;
            }
        });
    }

    public function forProperty(Property $property): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $property->workspace_id,
            'property_id' => $property->id,
        ]);
    }

    public function underMaintenance(): static
    {
        return $this->state(fn (): array => ['operational_status' => 'under_maintenance']);
    }

    public function retired(): static
    {
        return $this->state(fn (): array => ['operational_status' => 'retired']);
    }
}
