<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaintenanceCost>
 */
class MaintenanceCostFactory extends Factory
{
    /** @var class-string<MaintenanceCost> */
    protected $model = MaintenanceCost::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // The workspace rides the parent request (composite child FK).
            'maintenance_request_id' => MaintenanceRequest::factory(),
            'recorded_by_user_id' => User::factory(),
            'amount' => fake()->randomFloat(2, 100, 3000),
            'description' => fake()->randomElement([
                'Plumber labour + parts',
                'Electrician call-out',
                'Replacement appliance',
                'Repainting after repair',
            ]),
            'vendor' => fake()->boolean(70) ? fake()->company() : null,
            'reference' => fake()->boolean(60) ? fake()->numerify('INV-2026-####') : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (MaintenanceCost $cost): void {
            if (! array_key_exists('workspace_id', $cost->getAttributes())) {
                $cost->workspace_id = $cost->request->workspace_id;
            }
        });
    }

    public function forRequest(MaintenanceRequest $request): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $request->workspace_id,
            'maintenance_request_id' => $request->id,
        ]);
    }
}
