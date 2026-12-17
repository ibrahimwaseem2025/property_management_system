<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaintenanceRequest>
 */
class MaintenanceRequestFactory extends Factory
{
    /** @var class-string<MaintenanceRequest> */
    protected $model = MaintenanceRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // The workspace/branch ride the property (BR-81: the request is
            // handled by the property's branch) — resolved in afterMaking.
            'property_id' => Property::factory(),
            'lease_id' => null,
            'reported_by_user_id' => User::factory(),
            'category' => fake()->randomElement(['plumbing', 'electrical', 'appliance', 'structural', 'furniture', 'other']),
            'priority' => fake()->randomElement(['low', 'normal', 'high', 'urgent']),
            'title' => fake()->randomElement([
                'Kitchen sink leaking',
                'Aircon not cooling',
                'Bedroom window cracked',
                'Water heater tripping',
            ]),
            'description' => fake()->paragraph(),
            'status' => 'submitted',
            'assigned_to_user_id' => null,
            'is_owner_visible' => true,
            'is_client_visible' => true,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (MaintenanceRequest $request): void {
            $request->workspace_id = $request->property->workspace_id;
            $request->branch_id = $request->property->branch_id;
        });
    }

    public function forProperty(Property $property): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $property->workspace_id,
            'branch_id' => $property->branch_id,
            'property_id' => $property->id,
        ]);
    }

    public function reportedBy(User $user): static
    {
        return $this->state(fn (): array => ['reported_by_user_id' => $user->id]);
    }
}
