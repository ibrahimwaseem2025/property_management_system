<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Enums\PayoutStatus;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Leases\Models\Lease;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<OwnerPayout>
 */
class OwnerPayoutFactory extends Factory
{
    /** @var class-string<OwnerPayout> */
    protected $model = OwnerPayout::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lease = Lease::factory()->createOne();

        return [
            'workspace_id' => $lease->workspace_id,
            'branch_id' => $lease->branch_id,
            'owner_profile_id' => $lease->owner_profile_id,
            'lease_id' => $lease->id,
            'period_month' => Carbon::now()->startOfMonth()->toDateString(),
            'gross_rent' => '15000.00',
            'fees_total' => '1500.00',
            'net_amount' => '13500.00',
            'status' => PayoutStatus::Calculated,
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
            'branch_id' => $lease->branch_id,
            'owner_profile_id' => $lease->owner_profile_id,
            'lease_id' => $lease->id,
            'period_month' => $periodMonth,
        ]);
    }

    public function approved(): static
    {
        return $this->state(fn () => ['status' => PayoutStatus::Approved, 'approved_by_user_id' => User::factory(), 'approved_at' => now()]);
    }

    public function paid(): static
    {
        return $this->state(fn () => ['status' => PayoutStatus::Paid, 'paid_at' => now()]);
    }

    public function void(): static
    {
        return $this->state(fn () => ['status' => PayoutStatus::Void]);
    }
}
