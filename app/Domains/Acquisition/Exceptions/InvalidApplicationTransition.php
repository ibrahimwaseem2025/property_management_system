<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Exceptions;

use RuntimeException;

/**
 * An application was asked to move outside its ST-03 map, or to write
 * `converted_to_lease` through the acquisition service (that write is the
 * lease service's exclusively, R6). Controllers map this to a friendly
 * 422; the service boundary fails loudly here.
 */
class InvalidApplicationTransition extends RuntimeException {}
