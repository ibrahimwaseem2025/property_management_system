<?php

declare(strict_types=1);

namespace App\Domains\Property\Exceptions;

use RuntimeException;

/**
 * A lifecycle transition outside ST-01 was attempted. The controller layer
 * maps this to a 422 with a friendly message; the tests assert it at the
 * service boundary.
 */
class InvalidRegistrationTransition extends RuntimeException {}
