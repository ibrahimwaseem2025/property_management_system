<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingStatusHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ViewingStatusHistory>
 */
class ViewingStatusHistoryFactory extends Factory
{
    /** @var class-string<ViewingStatusHistory> */
    protected $model = ViewingStatusHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'viewing_id' => Viewing::factory(),
            'old_status' => fake()->randomElement(['scheduled', 'confirmed', 'rescheduled']),
            'new_status' => fake()->randomElement(['confirmed', 'completed', 'cancelled', 'no_show']),
            'changed_by_user_id' => User::factory(),
            'reason' => fake()->boolean(70) ? fake()->sentence() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ViewingStatusHistory $history): void {
            // The workspace rides the parent viewing (composite child FK).
            if (! array_key_exists('workspace_id', $history->getAttributes())) {
                $history->workspace_id = $history->viewing->workspace_id;
            }
        });
    }

    public function forViewing(Viewing $viewing): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $viewing->workspace_id,
            'viewing_id' => $viewing->id,
        ]);
    }

    public function system(): static
    {
        return $this->state(fn (): array => ['changed_by_user_id' => null]);
    }
}
