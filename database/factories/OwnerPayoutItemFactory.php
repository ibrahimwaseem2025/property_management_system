<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domains\Finance\Enums\PayoutItemType;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\OwnerPayoutItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OwnerPayoutItem>
 */
class OwnerPayoutItemFactory extends Factory
{
    /** @var class-string<OwnerPayoutItem> */
    protected $model = OwnerPayoutItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $payout = OwnerPayout::factory()->createOne();

        return [
            'workspace_id' => $payout->workspace_id,
            'owner_payout_id' => $payout->id,
            'lease_id' => $payout->lease_id,
            'item_type' => PayoutItemType::Rent,
            'amount' => '1000.00',
        ];
    }

    /**
     * Pin the whole FK set to ONE payout (composite-FK-safe).
     */
    public function forPayout(OwnerPayout $payout): static
    {
        return $this->state(fn () => ['workspace_id' => $payout->workspace_id, 'owner_payout_id' => $payout->id, 'lease_id' => $payout->lease_id]);
    }
}
