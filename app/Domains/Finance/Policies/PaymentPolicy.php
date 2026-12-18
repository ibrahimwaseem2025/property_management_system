<?php

declare(strict_types=1);

namespace App\Domains\Finance\Policies;

use App\Domains\Finance\Models\Payment;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * PaymentPolicy — deny-by-default staff access (`view finance`), the
 * client's identity-based self-read (BR-77), and the recording gate
 * (`record payments` — the BR-76 branch check is enforced inside
 * PaymentRecorder, the ledger's only writer).
 */
class PaymentPolicy
{
    public function view(User $user, Payment $payment, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $payment->workspace_id, $workspace)
            && ($user->can('view finance') || $user->can('record payments'));
    }

    public function record(User $user, ?Workspace $workspace = null): bool
    {
        return $user->can('record payments');
    }

    /**
     * The client's own read: the receipt belongs to THEIR lease.
     */
    public function viewOwn(User $user, Payment $payment, ?Workspace $workspace = null): bool
    {
        if (! $this->belongsToUserWorkspace($user, $payment->workspace_id, $workspace)) {
            return false;
        }

        return ClientProfile::query()
            ->where('workspace_id', $payment->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($payment->client_profile_id)
            ->exists();
    }

    private function belongsToUserWorkspace(User $user, int $rowWorkspaceId, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $rowWorkspaceId === (int) $workspace->id;
    }
}
