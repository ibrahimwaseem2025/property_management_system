<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * The allocation's soft-reversal state: `active` counts toward schedule
 * settlement; `reversed` is retained history (the audit trail) and counts
 * for nothing.
 */
enum PaymentAllocationStatus: string
{
    case Active = 'active';
    case Reversed = 'reversed';
}
