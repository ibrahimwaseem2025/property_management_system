<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Geography\Models\Island;
use App\Domains\Geography\Models\LocalArea;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocalArea>
 */
class LocalAreaFactory extends Factory
{
    /** @var class-string<LocalArea> */
    protected $model = LocalArea::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'island_id' => Island::factory(),
            'name' => fake()->unique()->words(2, true),
            'name_dv' => null,
            'is_active' => true,
        ];
    }
}
