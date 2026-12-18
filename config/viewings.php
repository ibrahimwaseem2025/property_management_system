<?php

declare(strict_types=1);

/**
 * Viewings — the Phase R5 viewings-and-feedback module: one escorted visit
 * per row, the structured feedback record and the owner-facing anonymised
 * aggregates. Viewings ride the `acquisition` module (no separate module
 * row); this config carries the reference scheme and the BR-42 meeting
 * window.
 */
return [
    // Reference: viewing references read `VW-ML-00001` — the branch-segmented
    // workspace_sequence scheme (segments come from the properties config).
    'reference' => [
        'viewing_prefix' => env('VIEWING_REFERENCE_PREFIX', 'VW-'),
    ],

    // BR-42: the escort-collision window (minutes). Two OPEN viewings whose
    // windows intersect cannot share an escort; a different escort never
    // collides. The approved schema carries no duration column, so this is
    // the fixed operational buffer (documented R5 decision).
    'duration_minutes' => (int) env('VIEWING_DURATION_MINUTES', 60),
];
