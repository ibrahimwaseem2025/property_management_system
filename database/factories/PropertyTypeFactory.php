<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Property\Models\PropertyType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PropertyType>
 */
class PropertyTypeFactory extends Factory
{
    /** @var class-string<PropertyType> */
    protected $model = PropertyType::class;

    public function definition(): array
    {
        $word = fake()->unique()->word();

        return [
            'code' => Str::snake($word),
            'name' => ucfirst($word),
            'description' => fake()->optional(0.5)->sentence(),
            'is_active' => true,
        ];
    }
}
