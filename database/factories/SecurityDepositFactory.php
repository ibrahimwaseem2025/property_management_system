<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Leases\Models\Lease;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SecurityDeposit>
 */
class SecurityDepositFactory extends Factory
{
    /** @var class-string<SecurityDeposit> */
    protected $model = SecurityDeposit::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lease = Lease::factory()->createOne();

        return [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'currency_code' => $lease->currency_code,
            'total_deposited' => '0.00',
            'total_deducted' => '0.00',
            'total_refunded' => '0.00',
            'balance' => '0.00',
        ];
    }

    /**
     * Pin the whole FK set to ONE lease (composite-FK-safe).
     */
    public function forLease(Lease $lease): static
    {
        return $this->state(fn () => [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'currency_code' => $lease->currency_code,
        ]);
    }
}
