<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Exceptions;

use RuntimeException;

/**
 * A viewing was asked to move outside its approved ST-04 map, or to
 * complete without its escort. Controllers map this to a friendly 422; the
 * service boundary fails loudly here.
 */
class InvalidViewingTransition extends RuntimeException {}
