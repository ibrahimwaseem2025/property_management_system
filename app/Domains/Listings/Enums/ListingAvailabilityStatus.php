<?php

declare(strict_types=1);

namespace App\Domains\Listings\Enums;

/**
 * The availability axis of a listing (FINAL-INTEGRATED-SCHEMA §2.4.1) —
 * the OFFER state, one of the three deliberate axes that must never be
 * conflated (§7.2):
 *
 *  - unit `operational_status` = physical condition (staff-managed, R2);
 *  - listing `availability_status` (THIS enum) = the offer state;
 *  - occupancy = DERIVED from the active lease (R6), stored nowhere.
 *
 * Write-path lockdown (roadmap §R3): `rented` and `available` are written
 * ONLY by the lease service in R6, `reserved` only by the application
 * service in R4 — there is NO staff path. Structural enforcement: the
 * column is not mass-assignable and ListingLifecycle exposes no setter;
 * the demo seeder stamps its reserved row via forceFill with a history row.
 */
enum ListingAvailabilityStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Rented = 'rented';
    case UnderMaintenance = 'under_maintenance';
    case Unavailable = 'unavailable';
}
