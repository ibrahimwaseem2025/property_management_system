<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * The statement line kinds. Rent items point at their receipt
 * (payment_id); fee items at their management_fees row;
 * `adjustment` is reserved for a later workstream's manual corrections.
 */
enum PayoutItemType: string
{
    case Rent = 'rent';
    case Fee = 'fee';
    case Adjustment = 'adjustment';
}
