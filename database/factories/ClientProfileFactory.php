<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Geography\Models\Country;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClientProfile>
 */
class ClientProfileFactory extends Factory
{
    /** @var class-string<ClientProfile> */
    protected $model = ClientProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Workspace-scoped rows (AD-03); see OwnerProfileFactory.
            'workspace_id' => Workspace::factory(),
            'user_id' => User::factory(),
            'branch_id' => null,
            'identity_registry_id' => null,
            'managed_by_user_id' => null,
            'status' => 'pending',
            'phone' => fake()->boolean(80) ? '+960 '.fake()->numerify('7######') : null,
            'alt_phone' => fake()->boolean(30) ? '+960 '.fake()->numerify('9######') : null,
            'date_of_birth' => fake()->boolean(60) ? fake()->dateTimeBetween('-60 years', '-18 years')->format('Y-m-d') : null,
            // BR-15: DOB is stored but never searchable and never enters
            // preference criteria.
            'nationality' => fake()->boolean(80) ? 'Maldivian' : null,
            'nationality_country_id' => null,
            'household_size' => fake()->boolean(70) ? fake()->numberBetween(1, 6) : null,
            'preferred_islands' => null,
            'min_bedrooms' => fake()->boolean(60) ? 1 : null,
            'max_bedrooms' => fake()->boolean(60) ? fake()->numberBetween(2, 4) : null,
            'furnished' => fake()->randomElement(['any', 'furnished', 'unfurnished']),
            'max_rent_budget' => fake()->boolean(70) ? fake()->numberBetween(8000, 25000) : null,
            'currency' => 'MVR',
            'notes' => null,
        ];
    }

    /**
     * An active, verified client (searchable / matchable).
     */
    public function active(): static
    {
        return $this->state(fn (): array => [
            'status' => 'active',
            'phone_verified_at' => now(),
            'verified_by_user_id' => User::factory(),
            'verified_at' => now(),
        ]);
    }

    /**
     * A blocked client (excluded from matching/applications).
     */
    public function blocked(): static
    {
        return $this->state(fn (): array => ['status' => 'blocked']);
    }

    /**
     * Attach an identity registry row in the SAME workspace (composite-FK
     * safe) and link it.
     */
    public function withIdentity(): static
    {
        return $this->afterCreating(function (ClientProfile $profile): void {
            $registry = IdentityRegistry::factory()->create([
                'workspace_id' => $profile->workspace_id,
            ]);
            $profile->linkIdentity($registry);
        });
    }

    /**
     * Link the client's nationality to the geography countries table.
     */
    public function withNationalityCountry(): static
    {
        return $this->state(fn (): array => [
            'nationality_country_id' => Country::factory(),
        ]);
    }

    /**
     * Pin to an existing workspace (keeps the composite FKs consistent).
     */
    public function inWorkspace($workspace): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $workspace instanceof Workspace ? $workspace->id : $workspace,
        ]);
    }
}
