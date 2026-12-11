<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Geography\Models\Country;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Country>
 */
class CountryFactory extends Factory
{
    /** @var class-string<Country> */
    protected $model = Country::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // ISO 3166-1 alpha-2, unique so multiple factory rows never hit
            // the DB unique constraint.
            'iso_code' => fake()->unique()->countryCode(),
            // iso3_code is optional; tests that need it pass it explicitly —
            // deriving a correct alpha-3 from a random alpha-2 would require
            // a mapping table this factory doesn't need.
            'iso3_code' => null,
            'name' => fake()->unique()->country(),
        ];
    }
}
