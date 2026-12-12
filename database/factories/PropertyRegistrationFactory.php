<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyRegistration>
 */
class PropertyRegistrationFactory extends Factory
{
    /** @var class-string<PropertyRegistration> */
    protected $model = PropertyRegistration::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // `workspace_id` is resolved to the submitting owner's workspace
            // (the composite FK (workspace_id, owner_profile_id) →
            // owner_profiles(workspace_id, id) rejects a mismatched pair) —
            // see configure(). Draft submissions only: lifecycle moves go
            // through PropertyLifecycle, never the factory.
            'owner_profile_id' => OwnerProfile::factory(),
            'branch_id' => null,
            'assigned_to_user_id' => null,
            'property_type_id' => PropertyType::factory(),
            'proposed_name' => fake()->boolean(80) ? fake()->randomElement(['Reef View Flat', 'Sea Breeze Apartment', 'Coastal Nest']) : null,
            'house_name' => fake()->boolean(50) ? fake()->lastName().' House' : null,
            'plot_name' => null,
            'goalhi' => fake()->boolean(60) ? fake()->randomElement(['Nirufenmagu', 'Lotus Magu', 'Haveeree Hingun']) : null,
            'island_id' => Island::factory(),
            'local_area_id' => null,
            'address_details' => fake()->boolean(40) ? fake()->sentence() : null,
            'room_count' => fake()->numberBetween(1, 5),
            'bathroom_count' => fake()->randomElement([1, 1.5, 2, 2.5]),
            'furnished_status' => fake()->randomElement(['unfurnished', 'semi_furnished', 'furnished']),
            'target_monthly_rent' => fake()->randomFloat(2, 8000, 35000),
            'currency_code' => 'MVR',
            'owner_verified_phone' => '+960 '.fake()->numerify('7######'),
            'status' => 'draft',
            'submitted_at' => null,
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
            'approved_property_id' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PropertyRegistration $registration): void {
            if (! array_key_exists('workspace_id', $registration->getAttributes())) {
                $registration->workspace_id = $registration->ownerProfile->workspace_id;
            }
        });
    }

    public function submitted(): static
    {
        return $this->state(fn (): array => [
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
    }

    public function underReview(): static
    {
        return $this->state(fn (): array => [
            'status' => 'under_review',
            'submitted_at' => now()->subDays(2),
            'assigned_to_user_id' => User::factory(),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => [
            'status' => 'rejected',
            'submitted_at' => now()->subDays(3),
            'reviewed_by_user_id' => User::factory(),
            'reviewed_at' => now()->subDay(),
            'rejection_reason' => 'Ownership deed missing',
        ]);
    }

    public function withdrawn(): static
    {
        return $this->state(fn (): array => ['status' => 'withdrawn']);
    }

    public function inWorkspace($workspace): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $workspace instanceof Workspace ? $workspace->id : $workspace,
        ]);
    }
}
