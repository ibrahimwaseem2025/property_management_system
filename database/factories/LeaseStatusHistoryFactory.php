<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseStatusHistory;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaseStatusHistory>
 */
class LeaseStatusHistoryFactory extends Factory
{
    /** @var class-string<LeaseStatusHistory> */
    protected $model = LeaseStatusHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lease_id' => Lease::factory(),
            'old_status' => fake()->randomElement(['draft', 'awaiting_signatures', 'partially_signed', 'active']),
            'new_status' => fake()->randomElement(['awaiting_signatures', 'partially_signed', 'active', 'terminated', 'expired']),
            'changed_by_user_id' => User::factory(),
            'reason' => fake()->boolean(70) ? fake()->sentence() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (LeaseStatusHistory $history): void {
            // The workspace rides the parent lease (composite child FK).
            if (! array_key_exists('workspace_id', $history->getAttributes())) {
                $history->workspace_id = $history->lease->workspace_id;
            }
        });
    }

    public function forLease(Lease $lease): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
        ]);
    }

    public function system(): static
    {
        return $this->state(fn (): array => ['changed_by_user_id' => null]);
    }
}
