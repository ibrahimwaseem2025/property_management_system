<?php

declare(strict_types=1);

namespace App\Domains\Chat\Exceptions;

use RuntimeException;

/**
 * BR-84 — the mediated-conversation rules refused the composition: a
 * thread without at least one staff participant (which includes the
 * forbidden private owner↔client direct chat, AC-9.3), or a context type
 * outside the mediated vocabulary.
 */
class MediatedConversationBlocked extends RuntimeException {}
