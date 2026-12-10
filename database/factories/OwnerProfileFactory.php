<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OwnerProfile>
 */
class OwnerProfileFactory extends Factory
{
    /** @var class-string<OwnerProfile> */
    protected $model = OwnerProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'phone' => fake()->boolean(80) ? '+960 '.fake()->numerify('7######') : null,
            'address' => fake()->boolean(70) ? fake()->streetAddress() : null,
            'island' => fake()->boolean(80) ? fake()->randomElement(['Malé', 'Hulhumalé', 'Villingili']) : null,
            'id_type' => 'national_id',
            'id_number' => 'A'.fake()->unique()->numerify('######'),
            'payout_method' => 'bank_transfer',
        ];
    }
}
