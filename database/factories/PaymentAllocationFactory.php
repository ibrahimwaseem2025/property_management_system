<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Enums\PaymentAllocationStatus;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\PaymentAllocation;
use App\Domains\Finance\Models\RentSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentAllocation>
 */
class PaymentAllocationFactory extends Factory
{
    /** @var class-string<PaymentAllocation> */
    protected $model = PaymentAllocation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $payment = Payment::factory()->createOne();

        return [
            'workspace_id' => $payment->workspace_id,
            'payment_id' => $payment->id,
            'rent_schedule_id' => null,
            'amount' => '1000.00',
            'status' => PaymentAllocationStatus::Active,
        ];
    }

    /**
     * Pin the whole FK set to ONE payment + schedule (composite-FK-safe).
     */
    public function forPayment(Payment $payment, RentSchedule $schedule, string $amount): static
    {
        return $this->state(fn () => [
            'workspace_id' => $payment->workspace_id,
            'payment_id' => $payment->id,
            'rent_schedule_id' => $schedule->id,
            'amount' => $amount,
        ]);
    }

    public function reversed(): static
    {
        return $this->state(fn () => ['status' => PaymentAllocationStatus::Reversed, 'reversed_at' => now()]);
    }
}
