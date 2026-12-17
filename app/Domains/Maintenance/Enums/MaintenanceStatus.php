<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Enums;

/**
 * ST-07 — the maintenance lifecycle (data-dictionary §8.1, workflows
 * WF-09). The vocabulary is also enforced by the DB CHECK/trigger on
 * maintenance_requests.status.
 */
enum MaintenanceStatus: string
{
    case Submitted = 'submitted';
    case Triaged = 'triaged';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    /** The states a new request can move FROM under submitted. */
    public function exits(): array
    {
        return match ($this) {
            self::Submitted => [self::Triaged, self::Cancelled],
            self::Triaged => [self::Assigned, self::Cancelled],
            self::Assigned => [self::InProgress],
            self::InProgress => [self::Resolved],
            self::Resolved => [self::Closed, self::InProgress], // reporter confirms, or reopen
            self::Closed, self::Cancelled => [],
        };
    }
}
