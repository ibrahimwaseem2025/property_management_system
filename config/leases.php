<?php

declare(strict_types=1);

/**
 * Leases — the Phase R6 leases-and-contracts module: the legally relevant
 * agreement, its document versions, the dual-signature evidence and the
 * activation/termination flows.
 *
 * This config seeds the module's default enabled state and the reference
 * scheme; at runtime the source of truth is the `modules` table (see
 * ModuleRegistry). The flag is only read when a module row does not yet
 * exist (fresh install / before seeding).
 */
return [
    // Default enabled state for the Leases module on a fresh install.
    'enabled' => (bool) env('LEASES_ENABLED', true),

    'reference' => [
        // Lease references read `LSE-ML-00001` — the branch-segmented
        // workspace_sequence scheme (segments come from the properties
        // configuration, shared across the housing domain).
        'lease_prefix' => env('LEASE_REFERENCE_PREFIX', 'LSE-'),
    ],
];
