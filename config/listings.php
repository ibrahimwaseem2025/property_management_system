<?php

declare(strict_types=1);

/**
 * Listings — the Phase R3 listings-and-availability module: the client-
 * visible advertisement of a unit, its publication lifecycle and the
 * search surface (published + available), deliberately separate from the
 * property record, the unit's condition and the actual occupancy.
 *
 * This config seeds the module's default enabled state and the listing
 * reference scheme; at runtime the source of truth is the `modules` table
 * (see ModuleRegistry), toggled from /admin/modules. The flag is only read
 * when a module row does not yet exist (fresh install / before seeding).
 */
return [
    // Default enabled state for the Listings module on a fresh install.
    'enabled' => (bool) env('LISTINGS_ENABLED', true),

    'reference' => [
        // Listing references read `LST-ML-00001` — `LST-` + the branch's
        // short segment + the zero-padded workspace_sequence value. The
        // branch segments are the properties configuration (one branch
        // vocabulary across the housing domain, `male→ML`, `hulhumale→HM`,
        // `villingili→VL`).
        'listing_prefix' => env('LISTING_REFERENCE_PREFIX', 'LST-'),
    ],
];
