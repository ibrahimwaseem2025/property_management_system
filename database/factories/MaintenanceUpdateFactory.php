<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Maintenance\Enums\MaintenanceUpdateVisibility;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceUpdate;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaintenanceUpdate>
 */
class MaintenanceUpdateFactory extends Factory
{
    /** @var class-string<MaintenanceUpdate> */
    protected $model = MaintenanceUpdate::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // The workspace rides the parent request (composite child FK).
            'maintenance_request_id' => MaintenanceRequest::factory(),
            'author_user_id' => User::factory(),
            'visibility' => fake()->randomElement(['public', 'internal']),
            'from_status' => null,
            'to_status' => null,
            'body' => fake()->sentence(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (MaintenanceUpdate $update): void {
            if (! array_key_exists('workspace_id', $update->getAttributes())) {
                $update->workspace_id = $update->request->workspace_id;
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

    public function public(): static
    {
        return $this->state(fn (): array => ['visibility' => MaintenanceUpdateVisibility::Public->value]);
    }

    public function internal(): static
    {
        return $this->state(fn (): array => ['visibility' => MaintenanceUpdateVisibility::Internal->value]);
    }
}
