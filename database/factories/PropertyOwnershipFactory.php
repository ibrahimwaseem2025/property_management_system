<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyOwnership>
 */
class PropertyOwnershipFactory extends Factory
{
    /** @var class-string<PropertyOwnership> */
    protected $model = PropertyOwnership::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // `workspace_id` is resolved to the parent property's workspace
            // and the owner profile is created IN that workspace (both
            // composite FKs reject mismatched pairs) — see configure().
            'property_id' => Property::factory(),
            'owner_profile_id' => null, // resolved in configure()
            'ownership_percentage' => '100.00',
            'valid_from' => now()->toDateString(),
            'valid_until' => null,
            'ownership_reference' => fake()->boolean(50) ? fake()->numerify('DEED-####-####') : null,
            'verification_status' => 'unverified',
            'recorded_by_user_id' => User::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (PropertyOwnership $ownership): void {
            if (! array_key_exists('workspace_id', $ownership->getAttributes())) {
                $ownership->workspace_id = $ownership->property->workspace_id;
            }

            if (! array_key_exists('owner_profile_id', $ownership->getAttributes())) {
                // The owner must belong to the SAME workspace (composite FK).
                $ownership->owner_profile_id = OwnerProfile::factory()->active()->createOne([
                    'workspace_id' => $ownership->workspace_id,
                ])->id;
            }
        });
    }

    public function verified(): static
    {
        return $this->state(fn (): array => ['verification_status' => 'verified']);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => ['verification_status' => 'rejected']);
    }

    /** A superseded row: closed on a given date (history, kept forever). */
    public function ended(string $until): static
    {
        return $this->state(fn (): array => ['valid_until' => $until]);
    }
}
