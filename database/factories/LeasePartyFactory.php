<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Models\LeaseParty;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaseParty>
 */
class LeasePartyFactory extends Factory
{
    /** @var class-string<LeaseParty> */
    protected $model = LeaseParty::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lease = Lease::factory()->createOne();
        $clientSide = fake()->boolean(70);

        return [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'owner_profile_id' => $clientSide ? null : OwnerProfile::factory()->active()->createOne(['workspace_id' => $lease->workspace_id])->id,
            'client_profile_id' => $clientSide ? ClientProfile::factory()->active()->createOne(['workspace_id' => $lease->workspace_id])->id : null,
            'party_role' => $clientSide
                ? fake()->randomElement(['co_tenant', 'guarantor'])
                : 'co_owner',
        ];
    }

    public function forLease(Lease $lease): static
    {
        return $this->state(fn () => ['workspace_id' => $lease->workspace_id, 'lease_id' => $lease->id]);
    }

    public function guarantor(): static
    {
        return $this->state(fn () => [
            'party_role' => 'guarantor',
            'owner_profile_id' => null,
            'client_profile_id' => ClientProfile::factory()->active()->createOne(['workspace_id' => Lease::query()->withoutGlobalScope('workspace')->latest('id')->value('workspace_id') ?? 1])->id,
        ]);
    }
}
