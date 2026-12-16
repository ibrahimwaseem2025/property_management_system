<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Viewings\Models\ViewingFeedback;
use App\Domains\Viewings\Models\ViewingFeedbackCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ViewingFeedback>
 */
class ViewingFeedbackFactory extends Factory
{
    /** @var class-string<ViewingFeedback> */
    protected $model = ViewingFeedback::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'viewing_id' => Viewing::factory(),
            'interested' => fake()->boolean(55),
            'sentiment' => fake()->randomElement(['positive', 'neutral', 'negative']),
            // Verbatim client words — staff-only surface.
            'comments' => fake()->paragraph(),
            // Staff-written anonymised note — the owner-facing surface.
            'owner_summary' => fake()->boolean(70) ? fake()->sentence() : null,
            'recorded_by_user_id' => User::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ViewingFeedback $feedback): void {
            if (! array_key_exists('workspace_id', $feedback->getAttributes())) {
                $feedback->workspace_id = $feedback->viewing->workspace_id;
            }
        });
    }

    public function forViewing(Viewing $viewing): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $viewing->workspace_id,
            'viewing_id' => $viewing->id,
            'recorded_by_user_id' => $viewing->staff_user_id ?? User::factory(),
        ]);
    }

    /**
     * Attach a set of standard reason codes (global reference rows).
     */
    public function withReasons(array $codes): static
    {
        return $this->afterCreating(function (ViewingFeedback $feedback) use ($codes): void {
            $categories = ViewingFeedbackCategory::query()->whereIn('code', $codes)->pluck('id');
            $feedback->categories()->sync($categories->all());
        });
    }

    public function interested(): static
    {
        return $this->state(fn (): array => ['interested' => true, 'sentiment' => 'positive']);
    }

    public function notInterested(): static
    {
        return $this->state(fn (): array => ['interested' => false, 'sentiment' => 'negative']);
    }
}
