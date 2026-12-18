<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Exceptions;

use RuntimeException;

/**
 * An illegal ST-07 transition was attempted (workflows ST-07). The
 * lifecycle is the only writer; controllers and policies surface this as
 * a 422.
 */
class InvalidMaintenanceTransition extends RuntimeException {}
