<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RentalApplication>
 */
class RentalApplicationFactory extends Factory
{
    /** @var class-string<RentalApplication> */
    protected $model = RentalApplication::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_reference' => 'APP-XX-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'listing_id' => PropertyListing::factory()->published(),
            'property_unit_id' => null, // resolved in configure()
            'client_profile_id' => ClientProfile::factory()->active(),
            'branch_id' => null, // resolved in configure()
            'source' => fake()->randomElement(['client_portal', 'staff_match', 'walk_in']),
            'requested_start_date' => now()->addDays(fake()->numberBetween(3, 45))->toDateString(),
            'requested_duration_months' => fake()->randomElement([6, 12, 24]),
            'offered_monthly_rent' => fake()->boolean(40) ? fake()->randomElement(['12000.00', '14000.00', '18000.00']) : null,
            'currency_code' => 'MVR',
            'message' => fake()->boolean(50) ? fake()->sentence() : null,
            'status' => 'submitted',
            'submitted_at' => now(),
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
            'decision_reason' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (RentalApplication $application): void {
            $attributes = $application->getAttributes();

            // The unit snapshot + branch ride the listing; the workspace
            // rides the client profile (composite-FK safety).
            if (! array_key_exists('property_unit_id', $attributes) || $attributes['property_unit_id'] === null) {
                $listing = PropertyListing::query()->withoutGlobalScope('workspace')->find($attributes['listing_id'] ?? $application->listing_id);
                $application->property_unit_id = $listing?->property_unit_id;
                $application->branch_id = $application->branch_id ?? $listing?->branch_id;
            }

            if (! array_key_exists('workspace_id', $attributes)) {
                $client = ClientProfile::query()->withoutGlobalScope('workspace')->find($application->client_profile_id);
                $application->workspace_id = $client !== null ? $client->workspace_id : $application->workspace_id;
            }
        });
    }

    /**
     * Pin the whole FK set: one client on one listing (composite-FK-safe).
     */
    public function forPair(ClientProfile $client, PropertyListing $listing): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $client->workspace_id,
            'listing_id' => $listing->id,
            'property_unit_id' => $listing->property_unit_id,
            'branch_id' => $listing->branch_id,
            'client_profile_id' => $client->id,
        ]);
    }

    // ── ST-03 states (the runtime write path is ApplicationLifecycle's
    // alone; factories bypass mass assignment) ──────────────────────────────

    public function underReview(): static
    {
        return $this->state(fn (): array => [
            'status' => 'under_review',
            'reviewed_by_user_id' => User::factory(),
            'reviewed_at' => now(),
        ]);
    }

    public function approved(): static
    {
        return $this->state(fn (): array => [
            'status' => 'approved',
            'reviewed_by_user_id' => User::factory(),
            'reviewed_at' => now(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => [
            'status' => 'rejected',
            'decision_reason' => fake()->sentence(),
        ]);
    }

    public function withdrawn(): static
    {
        return $this->state(fn (): array => ['status' => 'withdrawn']);
    }
}
