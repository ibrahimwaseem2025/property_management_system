<?php

/*
|--------------------------------------------------------------------------
| Access control (Phase 2)
|--------------------------------------------------------------------------
|
| Strings for the access-control enforcement middleware: the mandatory-MFA
| hold message shown when an administrative identity without a confirmed
| TOTP device is redirected to the profile page.
|
*/

return [
    'two_factor_required' => 'Two-factor authentication is required for your role. Set it up below to continue.',
];
