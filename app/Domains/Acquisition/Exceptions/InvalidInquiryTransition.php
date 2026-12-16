<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Exceptions;

use RuntimeException;

/**
 * An inquiry was asked to move outside its approved ST map, or to re-point
 * its client-profile identification after it was already set. Controllers
 * map this to a friendly 422; the service boundary fails loudly here.
 */
class InvalidInquiryTransition extends RuntimeException {}
