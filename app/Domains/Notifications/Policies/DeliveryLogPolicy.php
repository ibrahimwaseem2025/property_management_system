<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Policies;

use App\Domains\Notifications\Models\DeliveryLog;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * Delivery logs are STAFF/ADMIN read (the R8 assignment): portal parties
 * (owner/client profile holders) never see the communication telemetry —
 * not even their own rows. Envelope metadata only is stored, and only
 * staff read it.
 */
class DeliveryLogPolicy
{
    public function view(User $user, ?DeliveryLog $log = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        // Portal parties are excluded outright.
        if ($user->ownerProfiles()->exists() || $user->clientProfiles()->exists()) {
            return false;
        }

        if ($log === null) {
            return false;
        }

        $workspace = app(WorkspaceContext::class)->current();

        if ($workspace !== null) {
            return (int) $workspace->id === (int) $log->workspace_id
                || $log->workspace_id === null;
        }

        return true;
    }
}
