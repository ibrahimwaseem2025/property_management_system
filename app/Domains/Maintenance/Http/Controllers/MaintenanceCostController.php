<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Controllers;

use App\Domains\Maintenance\Exceptions\MaintenanceCostApprovalDenied;
use App\Domains\Maintenance\Http\Requests\RecordMaintenanceCostRequest;
use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Policies\MaintenanceCostPolicy;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * W5 — the STAFF cost lane over the existing MaintenanceLifecycle
 * primitives: recordCost (correctable until approval) and approveCost
 * (the four-eyes rule — no self-approval — lives in the service; the
 * policy adds the `record maintenance costs` + branch halves). Approved
 * rows are immutable at the model level; there is deliberately no update
 * route.
 */
final class MaintenanceCostController extends Controller
{
    use BroadcastsResourceChanges;

    public function store(RecordMaintenanceCostRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($form);
        $user = $form->user();

        // The parent request must be disclosed to the cost recorder:
        // workspace + branch (UD-01) + the permission → 404 otherwise.
        abort_unless((new MaintenanceCostPolicy)->recordOn($user, $maintenanceRequest, $workspace), 404);

        $cost = $lifecycle->recordCost($maintenanceRequest, $user, [
            'amount' => (string) $form->validated('amount'),
            'description' => (string) $form->validated('description'),
            'vendor' => $form->validated('vendor'),
            'reference' => $form->validated('reference'),
        ]);

        $this->broadcastResourceChanged('maintenance_costs', 'created', $cost->id, $cost->workspace_id);

        return back()->with('success', __('maintenance.cost_recorded'));
    }

    public function approve(Request $form, MaintenanceCost $maintenanceCost, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($form);
        $user = $form->user();

        abort_unless((new MaintenanceCostPolicy)->approve($user, $maintenanceCost, $workspace), 404);

        try {
            $lifecycle->approveCost($maintenanceCost, $user);
        } catch (MaintenanceCostApprovalDenied $exception) {
            // Four-eyes / already-approved: a business validation failure
            // (422), never a 500.
            throw ValidationException::withMessages(['cost' => $exception->getMessage()]);
        }

        $this->broadcastResourceChanged('maintenance_costs', 'updated', $maintenanceCost->id, $maintenanceCost->workspace_id);

        return back()->with('success', __('maintenance.cost_approved'));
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
