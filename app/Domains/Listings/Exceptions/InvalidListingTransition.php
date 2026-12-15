<?php

declare(strict_types=1);

namespace App\Domains\Listings\Exceptions;

use RuntimeException;

/**
 * A lifecycle transition outside the approved listing map was attempted —
 * or the publication gate refused the move (property not active, ownership
 * no longer current, unit not in working order, owner not active). The
 * controller layer maps this to a 422 with a friendly message; the tests
 * assert it at the service boundary.
 */
class InvalidListingTransition extends RuntimeException {}
