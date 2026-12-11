<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Geography\Models\Atoll;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Atoll>
 */
class AtollFactory extends Factory
{
    /** @var class-string<Atoll> */
    protected $model = Atoll::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Atoll '.fake()->unique()->word(),
            // Dhivehi names are never invented — NULL until an authoritative
            // source provides them.
            'name_dv' => null,
            'code' => fake()->unique()->lexify('??'),
        ];
    }
}
