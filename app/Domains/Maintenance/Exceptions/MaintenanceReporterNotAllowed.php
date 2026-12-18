<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Exceptions;

use RuntimeException;

/**
 * BR-80 — the reporter is not allowed to raise a request for this
 * property: a client without an ACTIVE lease on it, an owner who does not
 * own it, or a foreign-workspace actor. Deny by default.
 */
class MaintenanceReporterNotAllowed extends RuntimeException {}
