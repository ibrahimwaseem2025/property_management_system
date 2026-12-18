<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Enums\ManagementFeeStatus;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Leases\Models\Lease;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<ManagementFee>
 */
class ManagementFeeFactory extends Factory
{
    /** @var class-string<ManagementFee> */
    protected $model = ManagementFee::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lease = Lease::factory()->createOne();

        return [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'rate_type' => 'percentage',
            'rate_snapshot' => 10,
            'period_month' => Carbon::now()->startOfMonth()->toDateString(),
            'computed_amount' => '1000.00',
            'status' => ManagementFeeStatus::Active,
            'calculated_by_user_id' => User::factory(),
        ];
    }

    /**
     * Pin the whole FK set to ONE lease (composite-FK-safe).
     */
    public function forLease(Lease $lease, string $periodMonth): static
    {
        return $this->state(fn () => [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'period_month' => $periodMonth,
        ]);
    }

    public function void(): static
    {
        return $this->state(fn () => ['status' => ManagementFeeStatus::Void, 'voided_at' => now(), 'void_reason' => 'recompute']);
    }
}
