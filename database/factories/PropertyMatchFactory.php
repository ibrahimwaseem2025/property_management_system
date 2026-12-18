<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Acquisition\Models\MatchRun;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyMatch>
 */
class PropertyMatchFactory extends Factory
{
    /** @var class-string<PropertyMatch> */
    protected $model = PropertyMatch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'match_run_id' => MatchRun::factory(),
            'client_profile_id' => ClientProfile::factory()->active(),
            'client_preference_id' => ClientPreference::factory(),
            'listing_id' => PropertyListing::factory()->published(),
            'property_unit_id' => null, // resolved in configure()
            'match_score' => fake()->randomFloat(2, 30, 95),
            'match_reason' => [
                ['criterion' => 'rent', 'verdict' => 'met', 'detail' => 'within budget'],
                ['criterion' => 'bedrooms', 'verdict' => 'met', 'detail' => 'within the preferred band'],
            ],
            'match_source' => 'matchmaker',
            'status' => 'suggested',
            'generated_at' => fake()->dateTimeBetween('-30 days', 'now'),
            'reviewed_by_user_id' => fake()->boolean(40) ? User::factory() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PropertyMatch $match): void {
            $attributes = $match->getAttributes();

            // The unit snapshot rides the listing; the workspace rides the
            // client profile (composite FKs keep every pair workspace-safe).
            if (! array_key_exists('property_unit_id', $attributes) || $attributes['property_unit_id'] === null) {
                $listing = PropertyListing::query()->withoutGlobalScope('workspace')->find($attributes['listing_id'] ?? $match->listing_id);
                $match->property_unit_id = $listing?->property_unit_id;
            }

            if (! array_key_exists('workspace_id', $attributes)) {
                $client = ClientProfile::query()->withoutGlobalScope('workspace')->find($match->client_profile_id);
                $match->workspace_id = $client !== null ? $client->workspace_id : $match->workspace_id;
            }
        });
    }

    /**
     * Pin the whole FK set: one client, one listing, one run.
     */
    public function forPair(ClientProfile $client, PropertyListing $listing, ?MatchRun $run = null): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $client->workspace_id,
            'match_run_id' => $run?->id,
            'client_profile_id' => $client->id,
            'listing_id' => $listing->id,
            'property_unit_id' => $listing->property_unit_id,
        ]);
    }

    public function staffCreated(): static
    {
        return $this->state(fn (): array => [
            'match_run_id' => null,
            'match_source' => 'staff',
        ]);
    }

    public function contacted(): static
    {
        return $this->state(fn (): array => ['status' => 'contacted', 'reviewed_by_user_id' => User::factory()]);
    }

    public function dismissed(): static
    {
        return $this->state(fn (): array => ['status' => 'dismissed', 'reviewed_by_user_id' => User::factory()]);
    }
}
