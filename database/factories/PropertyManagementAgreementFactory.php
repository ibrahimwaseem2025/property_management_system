<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyManagementAgreement>
 */
class PropertyManagementAgreementFactory extends Factory
{
    /** @var class-string<PropertyManagementAgreement> */
    protected $model = PropertyManagementAgreement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // `workspace_id` resolves to the property's workspace; the
            // mandating owner is created in the SAME workspace (both
            // composite FKs reject mismatched pairs) — see configure().
            'property_id' => Property::factory(),
            'owner_profile_id' => null, // resolved in configure()
            'agreement_reference' => 'AGR-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 4, '0', STR_PAD_LEFT),
            'status' => 'draft',
            'effective_from' => now()->toDateString(),
            'effective_until' => null,
            'management_scope' => fake()->boolean(70) ? 'Rent collection, viewings, maintenance coordination' : null,
            // U5: NO universal commission — the fee terms are per agreement.
            'fee_type' => fake()->randomElement(['percentage', 'fixed_amount']),
            'fee_value' => fake()->randomElement([5, 7.5, 10, 1200, 1500]),
            'signed_at' => fake()->boolean(60) ? now()->subDays(fake()->numberBetween(1, 60)) : null,
            'created_by_user_id' => User::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PropertyManagementAgreement $agreement): void {
            if (! array_key_exists('workspace_id', $agreement->getAttributes())) {
                $agreement->workspace_id = $agreement->property->workspace_id;
            }

            if (! array_key_exists('owner_profile_id', $agreement->getAttributes())) {
                $agreement->owner_profile_id = OwnerProfile::factory()->active()->createOne([
                    'workspace_id' => $agreement->workspace_id,
                ])->id;
            }
        });
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['status' => 'active', 'signed_at' => now()->subDays(10)]);
    }

    public function percentageFee(float $rate = 7.5): static
    {
        return $this->state(fn (): array => ['fee_type' => 'percentage', 'fee_value' => $rate]);
    }

    public function fixedFee(float $amount = 1500): static
    {
        return $this->state(fn (): array => ['fee_type' => 'fixed_amount', 'fee_value' => $amount]);
    }
}
