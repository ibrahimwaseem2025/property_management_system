<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OwnerProfile>
 */
class OwnerProfileFactory extends Factory
{
    /** @var class-string<OwnerProfile> */
    protected $model = OwnerProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Workspace-scoped rows (AD-03): callers scope via
            // ->for($workspace, 'workspace') or an explicit workspace_id;
            // the default creates its own workspace so composite FKs stay
            // consistent.
            'workspace_id' => Workspace::factory(),
            'user_id' => User::factory(),
            'branch_id' => null,
            'identity_registry_id' => null,
            'status' => 'pending',
            'phone' => fake()->boolean(80) ? '+960 '.fake()->numerify('7######') : null,
            'alt_phone' => fake()->boolean(30) ? '+960 '.fake()->numerify('9######') : null,
            'address' => fake()->boolean(70) ? fake()->streetAddress() : null,
            'island' => fake()->boolean(80) ? fake()->randomElement(['Malé', 'Hulhumalé', 'Villingili']) : null,
            'payout_method' => 'bank_transfer',
            'bank_name' => fake()->boolean(40) ? fake()->randomElement(['Bank of Maldives', 'Maldives Islamic Bank']) : null,
            'bank_account_holder' => null,
            'bank_account_number' => null,
            'payout_notes' => null,
        ];
    }

    /**
     * An active, fully verified profile (the dataset's working owner).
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
     * A suspended profile (administratively paused).
     */
    public function suspended(): static
    {
        return $this->state(fn (): array => ['status' => 'suspended']);
    }

    /**
     * Encrypted payout details (ciphertext through the Laravel encrypted
     * cast — never plaintext at rest).
     */
    public function withBankDetails(): static
    {
        return $this->state(fn (): array => [
            'bank_name' => 'Bank of Maldives',
            'bank_account_holder' => fake()->name(),
            'bank_account_number' => fake()->numerify('77########'),
        ]);
    }

    /**
     * Attach an identity registry row in the SAME workspace (composite-FK
     * safe) and link it.
     */
    public function withIdentity(): static
    {
        return $this->afterCreating(function (OwnerProfile $profile): void {
            $registry = IdentityRegistry::factory()->create([
                'workspace_id' => $profile->workspace_id,
            ]);
            $profile->linkIdentity($registry);
        });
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
