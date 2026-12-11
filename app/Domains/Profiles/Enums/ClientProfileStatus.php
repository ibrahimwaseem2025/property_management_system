<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Enums;

/**
 * Client profile lifecycle (master blueprint §19, adapted by the approved
 * schema): pending = registered, not yet verified; active = verified and
 * searchable; inactive = dormant (no current search); blocked =
 * administratively excluded from matching/applications.
 */
enum ClientProfileStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Inactive = 'inactive';
    case Blocked = 'blocked';
}
