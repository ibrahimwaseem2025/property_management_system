<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Branches\Models\Branch;
use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
{
    /** @var class-string<Property> */
    protected $model = Property::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Composite-FK-safe defaults: `branch_id` is resolved in
            // configure() from the FINAL workspace (caller-pinned or fresh)
            // so the (workspace_id, branch_id) composite FK can never
            // mismatch — the same rule the raw-insert tests prove the DB
            // enforces. Same kit pattern as BranchServiceAreaFactory.
            'workspace_id' => Workspace::factory(),
            'property_code' => 'H4R-XX-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'property_type_id' => PropertyType::factory(),
            'name' => fake()->randomElement(['Reef View Flat', 'Ocean Breeze Residence', 'Huntheri Lodge', 'Palm Court']),
            'description' => fake()->boolean(60) ? fake()->paragraph() : null,
            'island_id' => Island::factory(),
            'local_area_id' => null,
            'house_name' => fake()->boolean(50) ? fake()->lastName().' House' : null,
            'plot_name' => fake()->boolean(30) ? fake()->numerify('Plot ##') : null,
            'goalhi' => fake()->boolean(60) ? fake()->randomElement(['Nirufenmagu', 'Henveiru Road', 'Orchid Magu']) : null,
            'address_line' => fake()->boolean(40) ? fake()->streetAddress() : null,
            'latitude' => null,
            'longitude' => null,
            'year_built' => fake()->boolean(70) ? fake()->numberBetween(1980, 2025) : null,
            'total_floors' => fake()->boolean(70) ? fake()->numberBetween(1, 12) : null,
            'operational_status' => 'active',
            'created_by_user_id' => User::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Property $property): void {
            // Only fill the branch when the caller did not supply one —
            // the composite FK (workspace_id, branch_id) →
            // branches(workspace_id, id) rejects a mismatched pair.
            if (! array_key_exists('branch_id', $property->getAttributes())) {
                $property->branch_id = Branch::factory()->createOne([
                    'workspace_id' => $property->workspace_id,
                ])->id;
            }
        });
    }

    /**
     * Pin the whole FK set to ONE workspace (the composite-FK safety the
     * tests and the seeder rely on).
     */
    public function inWorkspace($workspace): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $workspace instanceof Workspace ? $workspace->id : $workspace,
        ]);
    }

    public function retired(): static
    {
        return $this->state(fn (): array => ['operational_status' => 'retired']);
    }

    public function underMaintenance(): static
    {
        return $this->state(fn (): array => ['operational_status' => 'under_maintenance']);
    }

    public function withLocalArea(): static
    {
        return $this->afterCreating(function (Property $property): void {
            $area = LocalArea::factory()->create(['island_id' => $property->island_id]);
            $property->forceFill(['local_area_id' => $area->id])->save();
        });
    }
}
