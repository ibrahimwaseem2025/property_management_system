<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Exceptions;

use RuntimeException;

/**
 * The actor may not perform a reporter-privileged action (confirming the
 * close of a resolved request, flipping the portal visibility flags) —
 * only the reporter or managing staff may.
 */
class MaintenanceNotReportable extends RuntimeException {}
