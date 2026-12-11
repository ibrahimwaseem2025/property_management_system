<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientPreference>
 */
class ClientPreferenceFactory extends Factory
{
    /** @var class-string<ClientPreference> */
    protected $model = ClientPreference::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => ClientProfile::factory(),
            'client_profile_id' => ClientProfile::factory(),
            'preference_name' => fake()->optional(0.6)->words(2, true),
            'min_bedrooms' => fake()->optional(0.7)->numberBetween(1, 2),
            'max_bedrooms' => fake()->optional(0.7)->numberBetween(3, 5),
            'min_budget' => fake()->optional(0.5)->numberBetween(5000, 12000),
            'max_budget' => fake()->optional(0.8)->numberBetween(15000, 40000),
            'currency' => 'MVR',
            'furnished_preference' => fake()->randomElement(['any', 'furnished', 'unfurnished']),
            'preferred_lease_months' => fake()->optional(0.6)->randomElement([6, 12, 24]),
            'is_default' => false,
        ];
    }

    /**
     * The default preference row (one per client — partial unique index).
     */
    public function default(): static
    {
        return $this->state(fn (): array => [
            'preference_name' => null,
            'is_default' => true,
        ]);
    }

    /**
     * Derived from a client profile's legacy snapshot columns — the shape
     * the backfill produces.
     */
    public function fromProfile(ClientProfile $profile): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $profile->workspace_id,
            'client_profile_id' => $profile->id,
            'preference_name' => null,
            'min_bedrooms' => $profile->min_bedrooms,
            'max_bedrooms' => $profile->max_bedrooms,
            'min_budget' => null,
            'max_budget' => $profile->max_rent_budget,
            'currency' => $profile->currency,
            'furnished_preference' => $profile->furnished,
            'is_default' => true,
        ]);
    }
}
