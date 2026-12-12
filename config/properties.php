<?php

declare(strict_types=1);

/**
 * Properties — the Phase R2 property-foundation module: registrations,
 * approved properties, units, ownership history, management agreements,
 * media and the workspace_sequences reference infrastructure.
 *
 * This config seeds the module's default enabled state and the property
 * reference scheme; at runtime the source of truth is the `modules` table
 * (see ModuleRegistry), toggled from /admin/modules. The flag is only read
 * when a module row does not yet exist (fresh install / before seeding).
 */
return [
    // Default enabled state for the Properties module on a fresh install.
    'enabled' => (bool) env('PROPERTIES_ENABLED', true),

    'reference' => [
        // Property codes read `H4R-ML-00012` — `H4R-` + the branch's short
        // segment + the zero-padded workspace_sequence value.
        'property_prefix' => env('PROPERTY_CODE_PREFIX', 'H4R-'),
        // Branch slug → short segment for the code prefix (staff-adjustable
        // branch derivation does not change a code once issued).
        'branch_segments' => [
            'male' => 'ML',
            'hulhumale' => 'HM',
            'villingili' => 'VL',
        ],
        // Fallback for a branch without a configured segment: the first N
        // characters of the slug, uppercased.
        'segment_fallback_length' => 2,
    ],
];
