<?php

// Phase R7 — financial management configuration. Module on/off rides the
// same enabled flag the ModuleRegistry/ModuleSeeder read; there is no
// universal commission here by design (U5/BR-75): fee rules live on the
// property's active management agreement and are snapshotted at
// calculation time.

return [

    'enabled' => (bool) env('FINANCE_ENABLED', true),

    'reference' => [
        // Receipt numbers compose as RCP-<branch segment>-<padded value>
        // (the R2 ReferenceAllocator owns the workspace-sequential counter).
        'receipt_prefix' => env('FINANCE_RECEIPT_PREFIX', 'RCP-'),
        'payout_prefix' => env('FINANCE_PAYOUT_PREFIX', 'PYT-'),
    ],

    // The rolling scheduler's future-schedule horizon in months
    // (finance:generate-schedules). Activation lays the FULL term down;
    // the scheduler is the top-up path for term extensions and leases
    // created before the mechanism.
    'schedule_horizon_months' => (int) env('FINANCE_SCHEDULE_HORIZON_MONTHS', 3),

    // Payouts walk month-end calculation → Branch Manager approval → paid.
    'payouts' => [
        // Currency is always the lease's own snapshot (MVR per UD-13); this
        // switch only controls whether the scheduled calculation runs.
        'scheduled_calculation_enabled' => (bool) env('FINANCE_PAYOUT_SCHEDULER', true),
    ],
];
