<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Exceptions;

use RuntimeException;

/**
 * The matchmaker was asked to run for a client who is not matchable
 * (BR-17): the profile is not `active`, the phone is not verified, or the
 * default preference carries no max budget. The queued job surfaces this
 * as a run failure; the manual trigger maps it to a friendly 422.
 */
class MatchmakerBlocked extends RuntimeException {}
