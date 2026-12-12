<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * The property's lifecycle condition — the whole-asset operational state.
 * Deliberately distinct from unit condition (UnitOperationalStatus), listing
 * availability (R3) and actual occupancy (derived in R6, never stored).
 */
enum PropertyOperationalStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case UnderMaintenance = 'under_maintenance';
    case Retired = 'retired';
}
