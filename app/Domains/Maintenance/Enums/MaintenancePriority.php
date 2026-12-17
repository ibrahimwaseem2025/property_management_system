<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Enums;

/**
 * The triage-board urgency axis (data-dictionary §8.1). Also enforced by
 * the DB CHECK/trigger on maintenance_requests.priority.
 */
enum MaintenancePriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';
}
