<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * The deposit liability's movement kinds (BR-74): a deduction MUST carry
 * a reason (§17.5.6); a refund only leaves with Branch Manager approval
 * and never exceeds what was received.
 */
enum DepositTransactionType: string
{
    case Deposit = 'deposit';
    case Deduction = 'deduction';
    case Refund = 'refund';
}
