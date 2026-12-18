<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Finance\Models\DepositTransaction;
use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<DepositTransaction>
 */
class DepositTransactionFactory extends Factory
{
    /** @var class-string<DepositTransaction> */
    protected $model = DepositTransaction::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $deposit = SecurityDeposit::factory()->createOne();

        return [
            'workspace_id' => $deposit->workspace_id,
            'security_deposit_id' => $deposit->id,
            'type' => DepositTransactionType::Deposit,
            'amount' => '5000.00',
            'actor_id' => User::factory(),
            'occurred_at' => Carbon::now(),
        ];
    }

    /**
     * Pin the whole FK set to ONE deposit (composite-FK-safe).
     */
    public function forDeposit(SecurityDeposit $deposit): static
    {
        return $this->state(fn () => ['workspace_id' => $deposit->workspace_id, 'security_deposit_id' => $deposit->id]);
    }

    public function deduction(): static
    {
        return $this->state(fn () => ['type' => DepositTransactionType::Deduction, 'reason' => 'Damages']);
    }

    public function refund(): static
    {
        return $this->state(fn () => ['type' => DepositTransactionType::Refund]);
    }
}
