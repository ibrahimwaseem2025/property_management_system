<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Exceptions;

use RuntimeException;

/**
 * The cost-approval gate refused the action: the recorder cannot approve
 * their own cost (four-eyes), a row is already approved, or the actor
 * lacks the approval grade.
 */
class MaintenanceCostApprovalDenied extends RuntimeException {}
