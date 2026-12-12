<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * The unit's CONDITION. One of three deliberate state axes on a unit:
 * condition (this enum) ≠ listing availability (property_listings, R3)
 * ≠ actual occupancy (derived from the active lease, R6 — never stored).
 */
enum UnitOperationalStatus: string
{
    case Active = 'active';
    case UnderMaintenance = 'under_maintenance';
    case Unavailable = 'unavailable';
    case Retired = 'retired';
}
