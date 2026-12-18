<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\OwnerPayoutStatusHistory;
use App\Domains\Users\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OwnerPayoutStatusHistory>
 */
class OwnerPayoutStatusHistoryFactory extends Factory
{
    /** @var class-string<OwnerPayoutStatusHistory> */
    protected $model = OwnerPayoutStatusHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $payout = OwnerPayout::factory()->createOne();

        return [
            'workspace_id' => $payout->workspace_id,
            'owner_payout_id' => $payout->id,
            'from_status' => null,
            'to_status' => 'calculated',
            'actor_id' => User::factory(),
        ];
    }

    /**
     * Pin the whole FK set to ONE payout (composite-FK-safe).
     */
    public function forPayout(OwnerPayout $payout, string $from, string $to): static
    {
        return $this->state(fn () => ['workspace_id' => $payout->workspace_id, 'owner_payout_id' => $payout->id, 'from_status' => $from, 'to_status' => $to]);
    }
}
