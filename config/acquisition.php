<?php

declare(strict_types=1);

/**
 * Acquisition — the Phase R4 client-acquisition module: the inquiry queue,
 * the preference-driven matchmaker and the rental application pipeline.
 *
 * This config seeds the module's default enabled state and the reference
 * schemes; at runtime the source of truth is the `modules` table (see
 * ModuleRegistry), toggled from /admin/modules. The flag is only read when
 * a module row does not yet exist (fresh install / before seeding).
 */
return [
    // Default enabled state for the Acquisition module on a fresh install.
    'enabled' => (bool) env('ACQUISITION_ENABLED', true),

    'reference' => [
        // Inquiry references read `INQ-ML-00001` — the branch-segmented
        // workspace_sequence scheme (the branch segments are the properties
        // configuration, shared across the housing domain).
        'inquiry_prefix' => env('INQUIRY_REFERENCE_PREFIX', 'INQ-'),
        // Application references read `APP-ML-00001`.
        'application_prefix' => env('APPLICATION_REFERENCE_PREFIX', 'APP-'),
    ],

    'matchmaker' => [
        // Hard-filter weight normalisation: the score is a weighted blend of
        // the preference criteria; each component carries a share of 100.
        'weights' => [
            'rent' => 30,
            'bedrooms' => 25,
            'island' => 15,
            'local_area' => 10,
            'furnished' => 10,
            'lease_months' => 10,
        ],
    ],
];
