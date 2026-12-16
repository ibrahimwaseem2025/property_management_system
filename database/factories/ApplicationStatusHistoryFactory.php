<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Acquisition\Models\ApplicationStatusHistory;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApplicationStatusHistory>
 */
class ApplicationStatusHistoryFactory extends Factory
{
    /** @var class-string<ApplicationStatusHistory> */
    protected $model = ApplicationStatusHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_id' => RentalApplication::factory(),
            'old_status' => fake()->randomElement(['submitted', 'under_review', 'additional_information_required']),
            'new_status' => fake()->randomElement(['under_review', 'approved', 'rejected', 'withdrawn']),
            'changed_by_user_id' => User::factory(),
            'reason' => fake()->boolean(70) ? fake()->sentence() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ApplicationStatusHistory $history): void {
            // The workspace rides the parent application — the child's
            // workspace_id must match (composite child FK + isolation).
            if (! array_key_exists('workspace_id', $history->getAttributes())) {
                $history->workspace_id = $history->application->workspace_id;
            }
        });
    }

    public function forApplication(RentalApplication $application): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $application->workspace_id,
            'application_id' => $application->id,
        ]);
    }

    public function system(): static
    {
        return $this->state(fn (): array => ['changed_by_user_id' => null]);
    }
}
