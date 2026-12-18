<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * Which writer produced the schedule row: the lease activation
 * transaction (the R6 seam) or the rolling scheduler command. Audit
 * provenance for the receivable table.
 */
enum ScheduleSource: string
{
    case Activation = 'activation';
    case Scheduler = 'scheduler';
}
