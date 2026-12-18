<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * The payout's state walk: calculated → approved (Branch Manager, BR-74/75
 * gates) → paid (bank reference stamped); `void` from calculated/approved
 * for corrections — a paid payout is locked history.
 */
enum PayoutStatus: string
{
    case Calculated = 'calculated';
    case Approved = 'approved';
    case Paid = 'paid';
    case Void = 'void';
}
