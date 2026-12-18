<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Acquisition\Models\MatchRun;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MatchRun>
 */
class MatchRunFactory extends Factory
{
    /** @var class-string<MatchRun> */
    protected $model = MatchRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_profile_id' => ClientProfile::factory()->active(),
            'client_preference_id' => ClientPreference::factory(),
            'trigger' => fake()->randomElement(['manual', 'listing_published', 'scheduled']),
            'status' => 'completed',
            'candidates_evaluated' => fake()->numberBetween(0, 40),
            'matches_created' => fake()->numberBetween(0, 8),
            'generated_at' => fake()->dateTimeBetween('-30 days', 'now'),
            'generated_by_user_id' => fake()->boolean(70) ? User::factory() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (MatchRun $run): void {
            // The workspace rides the client profile — the run must live in
            // the profile's workspace (composite FK + isolation).
            if (! array_key_exists('workspace_id', $run->getAttributes())) {
                $run->workspace_id = $run->clientProfile->workspace_id;
            }
        });
    }

    public function forClient(ClientProfile $client, ?ClientPreference $preference = null): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $client->workspace_id,
            'client_profile_id' => $client->id,
            'client_preference_id' => $preference?->id,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => ['status' => 'failed']);
    }

    public function running(): static
    {
        return $this->state(fn (): array => ['status' => 'running']);
    }
}
