<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * The receivable's charge kind (BR-70): the advance and the monthly
 * rents are separate charges — both can fall in the start month, so the
 * live-uniqueness key carries the kind (the lease_charges key precedent).
 */
enum ScheduleChargeKind: string
{
    case AdvanceRent = 'advance_rent';
    case MonthlyRent = 'monthly_rent';
}
