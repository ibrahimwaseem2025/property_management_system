<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Enums;

/**
 * BR-82 — the update visibility: `public` rows flow into the owner and
 * client portal payloads, `internal` rows are staff-only and must NEVER
 * leak into a portal payload. Also enforced by the DB CHECK/trigger.
 */
enum MaintenanceUpdateVisibility: string
{
    case Public = 'public';
    case Internal = 'internal';
}
