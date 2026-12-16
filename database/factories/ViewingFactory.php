<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Viewing>
 */
class ViewingFactory extends Factory
{
    /** @var class-string<Viewing> */
    protected $model = Viewing::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'viewing_reference' => 'VW-XX-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'listing_id' => PropertyListing::factory()->published(),
            'property_id' => null, // resolved in configure()
            'property_unit_id' => null, // resolved in configure()
            'client_profile_id' => ClientProfile::factory()->active(),
            'branch_id' => null, // resolved in configure()
            'staff_user_id' => fake()->boolean(70) ? User::factory() : null,
            'scheduled_at' => now()->addDays(fake()->numberBetween(1, 10))->startOfMinute(),
            'status' => 'scheduled',
            'completed_at' => null,
            'staff_notes' => fake()->boolean(40) ? fake()->sentence() : null,
            'cancellation_reason' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Viewing $viewing): void {
            $attributes = $viewing->getAttributes();

            // The snapshots ride the listing; the workspace rides the client
            // profile (composite-FK safety, kit pattern).
            if ($attributes['property_unit_id'] === null) {
                $listing = PropertyListing::query()
                    ->withoutGlobalScope('workspace')
                    ->find($attributes['listing_id'] ?? $viewing->listing_id);
                $viewing->property_id = $listing?->property_id;
                $viewing->property_unit_id = $listing?->property_unit_id;
                $viewing->branch_id = $viewing->branch_id ?? $listing?->branch_id;
            }

            if (! array_key_exists('workspace_id', $attributes)) {
                $client = ClientProfile::query()->withoutGlobalScope('workspace')->find($viewing->client_profile_id);
                $viewing->workspace_id = $client !== null ? $client->workspace_id : $viewing->workspace_id;
            }
        });
    }

    /**
     * Pin the whole FK set to ONE listing (composite-FK-safe).
     */
    public function forListing($listing): static
    {
        return $this->state(fn () => [
            'workspace_id' => $listing->workspace_id,
            'listing_id' => $listing->id,
            'property_id' => $listing->property_id,
            'property_unit_id' => $listing->property_unit_id,
            'branch_id' => $listing->branch_id,
        ]);
    }

    // ── ST-04 states (the runtime write path is ViewingLifecycle's alone;
    // factories bypass mass assignment) ─────────────────────────────────────

    public function confirmed(): static
    {
        return $this->state(fn (): array => ['status' => 'confirmed']);
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'completed',
            'completed_at' => now()->subHours(fake()->numberBetween(1, 72)),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => ['status' => 'cancelled', 'cancellation_reason' => fake()->sentence()]);
    }

    public function noShow(): static
    {
        return $this->state(fn (): array => ['status' => 'no_show']);
    }

    public function rescheduled(): static
    {
        return $this->state(fn (): array => ['status' => 'rescheduled']);
    }
}
