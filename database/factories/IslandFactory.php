<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Geography\Models\Atoll;
use App\Domains\Geography\Models\Island;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Island>
 */
class IslandFactory extends Factory
{
    /** @var class-string<Island> */
    protected $model = Island::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'atoll_id' => Atoll::factory(),
            // unique() across the whole test process keeps the
            // unique(atoll_id, name) constraint happy even when several
            // islands share one atoll.
            'name' => fake()->unique()->city(),
            'name_dv' => null,
            'island_code' => null,
            'is_active' => true,
        ];
    }
}
