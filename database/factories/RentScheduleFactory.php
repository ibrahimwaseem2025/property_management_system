<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Enums\RentScheduleStatus;
use App\Domains\Finance\Enums\ScheduleSource;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Leases\Models\Lease;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<RentSchedule>
 */
class RentScheduleFactory extends Factory
{
    /** @var class-string<RentSchedule> */
    protected $model = RentSchedule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lease = Lease::factory()->createOne();

        return [
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'period_month' => Carbon::now()->startOfMonth()->toDateString(),
            'due_date' => Carbon::now()->startOfMonth()->addDays(14)->toDateString(),
            'amount' => $lease->monthly_rent,
            'status' => RentScheduleStatus::Pending,
            'generated_from' => ScheduleSource::Activation,
        ];
    }

    /**
     * Pin the whole FK set to ONE lease (composite-FK-safe).
     */
    public function forLease(Lease $lease, ?string $periodMonth = null): static
    {
        return $this->state(fn () => array_filter([
            'workspace_id' => $lease->workspace_id,
            'lease_id' => $lease->id,
            'period_month' => $periodMonth,
        ]));
    }

    public function partial(): static
    {
        return $this->state(fn () => ['status' => RentScheduleStatus::Partial]);
    }

    public function settled(): static
    {
        return $this->state(fn () => ['status' => RentScheduleStatus::Settled, 'settled_at' => now()]);
    }

    public function void(): static
    {
        return $this->state(fn () => ['status' => RentScheduleStatus::Void, 'voided_at' => now(), 'void_reason' => 'correction']);
    }
}
