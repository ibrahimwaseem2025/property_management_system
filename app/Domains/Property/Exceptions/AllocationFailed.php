<?php

declare(strict_types=1);

namespace App\Domains\Property\Exceptions;

use RuntimeException;

/**
 * The reference allocator refused an allocation (unknown sequence type,
 * empty prefix) or exhausted its retry budget under a lazy-create race.
 */
class AllocationFailed extends RuntimeException {}
