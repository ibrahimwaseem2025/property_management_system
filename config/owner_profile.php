<?php

/**
 * Owner profile — the Property Owner identity module (Phase 2). This config
 * seeds the module's default enabled state; at runtime the source of truth
 * is the `modules` table (see ModuleRegistry), toggled from /admin/modules.
 * This flag is only read when a module row does not yet exist (fresh install
 * / before seeding) or as a fallback when the registry can't be read.
 */
return [
    // Default enabled state for the Owner Profiles module on a fresh install.
    'enabled' => (bool) env('OWNER_PROFILE_ENABLED', true),
];
