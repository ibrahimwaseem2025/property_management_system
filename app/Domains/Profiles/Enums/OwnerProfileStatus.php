<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Enums;

/**
 * Owner profile lifecycle (master blueprint §19, adapted by the approved
 * schema): pending = registered, not yet verified; active = verified and
 * in good standing; suspended = administratively paused.
 */
enum OwnerProfileStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
}
