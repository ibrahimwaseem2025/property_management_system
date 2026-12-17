<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceStatusHistory;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MaintenanceStatusHistory>
 */
class MaintenanceStatusHistoryFactory extends Factory
{
    /** @var class-string<MaintenanceStatusHistory> */
    protected $model = MaintenanceStatusHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // The workspace rides the parent request (composite child FK).
            'maintenance_request_id' => MaintenanceRequest::factory(),
            'old_status' => fake()->randomElement(['submitted', 'triaged', 'assigned', 'in_progress']),
            'new_status' => fake()->randomElement(['triaged', 'assigned', 'in_progress', 'resolved', 'closed']),
            'changed_by_user_id' => User::factory(),
            'reason' => fake()->boolean(30) ? fake()->sentence() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (MaintenanceStatusHistory $history): void {
            if (! array_key_exists('workspace_id', $history->getAttributes())) {
                $history->workspace_id = $history->request->workspace_id;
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
