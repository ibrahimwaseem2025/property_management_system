<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * The rent schedule's DERIVED settlement state (BR-73): `partial` and
 * `settled` are derived from Σ active allocations — the services own the
 * derivation; "overdue" stays COMPUTED (due date passed, not settled) and
 * is never stored.
 */
enum RentScheduleStatus: string
{
    case Pending = 'pending';
    case Partial = 'partial';
    case Settled = 'settled';
    case Void = 'void';
}
