<?php

// Phase R8 — maintenance and communication configuration. Module on/off
// rides the same enabled flag the ModuleRegistry/ModuleSeeder read. The
// reminder windows and the ST-07 vocabulary live in app settings / the
// migrations; nothing here needs a runtime switch beyond the module flag.

return [

    'enabled' => (bool) env('MAINTENANCE_ENABLED', true),
];
