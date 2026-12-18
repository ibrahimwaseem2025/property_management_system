<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Leases\Models\Lease;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Lease>
 */
class LeaseFactory extends Factory
{
    /** @var class-string<Lease> */
    protected $model = Lease::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $listing = PropertyListing::factory()->published()->createOne();
        $start = now()->addDays(fake()->numberBetween(3, 30))->startOfDay();

        return [
            'lease_reference' => 'LSE-XX-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'property_id' => $listing->property_id,
            'property_unit_id' => $listing->property_unit_id,
            'owner_profile_id' => $listing->owner_profile_id,
            'client_profile_id' => ClientProfile::factory()->active()->createOne(['workspace_id' => $listing->workspace_id, 'phone_verified_at' => now()])->id,
            'branch_id' => $listing->branch_id,
            'executing_staff_user_id' => User::factory(),
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addMonthsNoOverflow(12)->subDay()->toDateString(),
            'duration_months' => 12,
            'monthly_rent' => fake()->randomElement(['9500.00', '12500.00', '15000.00', '22000.00']),
            'advance_amount' => '0.00',
            'security_deposit_amount' => '0.00',
            'currency_code' => 'MVR',
            'payment_frequency' => 'monthly',
            'status' => 'draft',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Lease $lease): void {
            if (! array_key_exists('workspace_id', $lease->getAttributes())) {
                $listing = PropertyListing::query()->withoutGlobalScope('workspace')->find($lease->property_unit_id);
                $lease->workspace_id = $listing !== null ? $listing->workspace_id : $lease->workspace_id;
            }
        });
    }

    /**
     * Pin the whole FK set to ONE listing (composite-FK-safe).
     */
    public function forListing(PropertyListing $listing): static
    {
        return $this->state(fn () => [
            'workspace_id' => $listing->workspace_id,
            'property_id' => $listing->property_id,
            'property_unit_id' => $listing->property_unit_id,
            'owner_profile_id' => $listing->owner_profile_id,
            'branch_id' => $listing->branch_id,
        ]);
    }

    // ── ST-05 states (the runtime write path is LeaseLifecycle's alone;
    // factories bypass mass assignment) ─────────────────────────────────────

    public function approved(): static
    {
        return $this->state(fn (): array => [
            'approved_by_user_id' => User::factory(),
            'approved_at' => now(),
        ]);
    }

    public function awaitingSignatures(): static
    {
        return $this->state(fn (): array => [
            'status' => 'awaiting_signatures',
            'approved_by_user_id' => User::factory(),
            'approved_at' => now(),
            'generated_at' => now(),
        ]);
    }

    public function active(): static
    {
        return $this->state(fn (): array => [
            'status' => 'active',
            'approved_by_user_id' => User::factory(),
            'approved_at' => now()->subDays(5),
            'generated_at' => now()->subDays(5),
            'fully_signed_at' => now()->subDays(4),
            'activated_at' => now()->subDays(4),
        ]);
    }

    public function terminated(): static
    {
        return $this->state(fn (): array => [
            'status' => 'terminated',
            'activated_at' => now()->subMonths(2),
            'terminated_at' => now()->subDays(3),
            'termination_reason' => fake()->sentence(),
        ]);
    }

    public function expiringOn(string $date): static
    {
        return $this->state(fn () => [
            'start_date' => Carbon::parse($date)->subMonths(12)->addDay()->toDateString(),
            'end_date' => Carbon::parse($date)->toDateString(),
        ]);
    }
}
