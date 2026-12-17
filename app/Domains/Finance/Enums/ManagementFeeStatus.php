<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * One ACTIVE fee per (lease, period) — the partial unique index referees;
 * `void` rows are the recompute trail and count for nothing.
 */
enum ManagementFeeStatus: string
{
    case Active = 'active';
    case Void = 'void';
}
