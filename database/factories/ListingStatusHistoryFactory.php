<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Listings\Models\ListingStatusHistory;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListingStatusHistory>
 */
class ListingStatusHistoryFactory extends Factory
{
    /** @var class-string<ListingStatusHistory> */
    protected $model = ListingStatusHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'listing_id' => PropertyListing::factory(),
            'old_status' => fake()->randomElement(['draft', 'published', 'suspended']),
            'new_status' => fake()->randomElement(['published', 'suspended', 'expired', 'withdrawn']),
            'changed_by_user_id' => User::factory(),
            'reason' => fake()->boolean(70) ? fake()->sentence() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ListingStatusHistory $history): void {
            // The workspace rides the parent listing — the child's
            // workspace_id must match its listing's (workspace cascade +
            // isolation scope).
            if (! array_key_exists('workspace_id', $history->getAttributes())) {
                $history->workspace_id = $history->listing->workspace_id;
            }
        });
    }

    public function forListing(PropertyListing $listing): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $listing->workspace_id,
            'listing_id' => $listing->id,
        ]);
    }

    public function system(): static
    {
        return $this->state(fn (): array => ['changed_by_user_id' => null]);
    }
}
