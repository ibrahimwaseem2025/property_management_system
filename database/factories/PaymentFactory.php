<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Models\Payment;
use App\Domains\Leases\Models\Lease;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /** @var class-string<Payment> */
    protected $model = Payment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lease = Lease::factory()->createOne();

        return [
            'workspace_id' => $lease->workspace_id,
            'branch_id' => $lease->branch_id,
            'lease_id' => $lease->id,
            'client_profile_id' => $lease->client_profile_id,
            'receipt_number' => 'RCP-'.str_pad((string) fake()->unique()->numberBetween(1, 99999), 5, '0', STR_PAD_LEFT),
            'type' => PaymentType::Payment,
            'amount' => fake()->randomElement(['2500.00', '5000.00', '15000.00']),
            'method' => PaymentMethod::BankTransfer,
            'paid_at' => Carbon::now()->toDateString(),
            'recorded_by_user_id' => User::factory(),
        ];
    }

    /**
     * Pin the whole FK set to ONE lease (composite-FK-safe).
     */
    public function forLease(Lease $lease): static
    {
        return $this->state(fn () => [
            'workspace_id' => $lease->workspace_id,
            'branch_id' => $lease->branch_id,
            'lease_id' => $lease->id,
            'client_profile_id' => $lease->client_profile_id,
        ]);
    }

    public function reversal(Payment $parent): static
    {
        return $this->state(fn () => [
            'workspace_id' => $parent->workspace_id,
            'branch_id' => $parent->branch_id,
            'lease_id' => $parent->lease_id,
            'client_profile_id' => $parent->client_profile_id,
            'type' => PaymentType::Reversal,
            'amount' => $parent->amount,
            'parent_payment_id' => $parent->id,
        ]);
    }
}
