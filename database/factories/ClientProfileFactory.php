<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientProfile>
 */
class ClientProfileFactory extends Factory
{
    /** @var class-string<ClientProfile> */
    protected $model = ClientProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'phone' => fake()->boolean(80) ? '+960 '.fake()->numerify('7######') : null,
            'nationality' => fake()->boolean(80) ? 'Maldivian' : null,
            'household_size' => fake()->boolean(70) ? fake()->numberBetween(1, 6) : null,
            'max_rent_budget' => fake()->boolean(70) ? fake()->numberBetween(8000, 25000) : null,
            'furnished' => fake()->randomElement(['any', 'furnished', 'unfurnished']),
        ];
    }
}
