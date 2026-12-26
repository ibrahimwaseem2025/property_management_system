<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Controllers;

use App\Domains\Finance\Http\Requests\ReverseAllocationRequest;
use App\Domains\Finance\Models\PaymentAllocation;
use App\Domains\Finance\Policies\PaymentAllocationPolicy;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * W4 — the STAFF allocation-reversal surface. A reversed allocation is
 * a SOFT flip (status=reversed + actor + moment) — the row REMAINS as
 * the audit trail and is never deleted (append-only discipline). The
 * reason is mandatory; the schedule status re-derives inside
 * AllocationService (a refused reversal — already reversed, no reason —
 * is a 422).
 */
final class PaymentAllocationController extends Controller
{
    use BroadcastsResourceChanges;

    public function reverse(ReverseAllocationRequest $request, PaymentAllocation $paymentAllocation, AllocationService $allocations): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new PaymentAllocationPolicy)->manage($user, $paymentAllocation, $workspace), 404);

        $allocations->reverseAllocation($paymentAllocation, $user, (string) $request->input('reason'));

        $this->broadcastResourceChanged('finance', 'updated', $paymentAllocation->payment_id, $paymentAllocation->workspace_id);

        return back()->with('success', __('finance.allocations.reversed'));
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }
}
