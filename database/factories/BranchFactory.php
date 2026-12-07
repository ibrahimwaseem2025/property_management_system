<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Branches\Models\Branch;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    /** @var class-string<Branch> */
    protected $model = Branch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = ucwords(fake()->unique()->words(2, true));

        return [
            'workspace_id' => Workspace::factory(),
            'name' => $name,
            // The controller generates the same way (Str::slug); keeping the
            // factory consistent means slug-uniqueness assertions in tests
            // behave identically with or without it.
            'slug' => Str::slug($name) ?: 'branch',
            'address' => fake()->boolean(70) ? fake()->streetAddress() : null,
            'is_active' => true,
        ];
    }

    /**
     * An archived (inactive) branch.
     */
    public function archived(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
