<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Controllers;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Enums\ManagementFeeStatus;
use App\Domains\Finance\Http\Requests\CalculateFeeRequest;
use App\Domains\Finance\Http\Requests\VoidFeeRequest;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Finance\Policies\ManagementFeePolicy;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Leases\Models\Lease;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W4 — the STAFF management-fee surface: branch-scoped reads, calculate
 * on a lease via FeeCalculator::calculate (the fee rule comes from the
 * property's ACTIVE management agreement — U5; a missing agreement is
 * the service's 422, never a default rate), and void via
 * FeeCalculator::voidFee (mandatory reason — the recompute trail).
 *
 * The lease-level branch gate (UD-01) rides BranchAccess on the lease's
 * branch.
 */
final class ManagementFeeController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view finance') || $user->can('manage fees');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $visibleBranchIds = $branchAccess->branchIdsFor($user, $workspace->id);

        $fees = ManagementFee::query()
            ->with(['lease:id,lease_reference,branch_id'])
            ->whereHas('lease', fn (Builder $q) => $this->scopeBranch($q, $visibleBranchIds, $request))
            ->when($request->filled('lease_id'), fn (Builder $q) => $q->where('lease_id', (int) $request->input('lease_id')))
            ->when($request->filled('status') && in_array($request->string('status')->toString(), array_column(ManagementFeeStatus::cases(), 'value'), true), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('period_month'), fn (Builder $q) => $q->whereDate('period_month', $request->string('period_month')->toString().'-01'))
            ->orderByDesc('management_fees.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Finance/Fees/Index', [
            'fees' => [
                'data' => collect($fees->items())->map(fn (ManagementFee $row): array => $this->row($row)),
                'current_page' => $fees->currentPage(),
                'last_page' => $fees->lastPage(),
                'total' => $fees->total(),
                'per_page' => $fees->perPage(),
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'filters' => [
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'lease_id' => $request->filled('lease_id') ? (int) $request->input('lease_id') : null,
                'status' => $request->string('status')->toString() ?: null,
                'period_month' => $request->string('period_month')->toString() ?: null,
            ],
        ]);
    }

    public function show(Request $request, ManagementFee $managementFee): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new ManagementFeePolicy)->view($user, $managementFee, $workspace), 404);

        $managementFee->load(['lease:id,lease_reference']);

        return Inertia::render('Finance/Fees/Show', [
            'fee' => $this->row($managementFee),
        ]);
    }

    /**
     * Calculate the fee for one lease-period from the property's active
     * agreement. `manage fees` + the lease's branch (UD-01).
     */
    public function calculate(CalculateFeeRequest $request, Lease $lease, FeeCalculator $fees): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless($user->can('manage fees')
            && app(BranchAccess::class)->canAccess($user, $lease->branch_id, $workspace->id), 404);

        $fee = $fees->calculate($lease, $request->string('period_month')->toString(), $user);

        $this->broadcastResourceChanged('finance', 'created', $fee->id, $fee->workspace_id);

        return back()->with('success', __('finance.fees.calculated'));
    }

    /**
     * Void an active fee (mandatory reason — nothing is deleted).
     */
    public function void(VoidFeeRequest $request, ManagementFee $managementFee, FeeCalculator $fees): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new ManagementFeePolicy)->manage($user, $managementFee, $workspace), 404);

        $fees->voidFee($managementFee, $user, (string) $request->input('reason'));

        $this->broadcastResourceChanged('finance', 'updated', $managementFee->id, $managementFee->workspace_id);

        return back()->with('success', __('finance.fees.voided'));
    }

    /**
     * @param  list<int>|null  $visibleBranchIds  null = unrestricted
     */
    private function scopeBranch(Builder $query, ?array $visibleBranchIds, Request $request): Builder
    {
        if ($visibleBranchIds === null) {
            return $query;
        }

        if ($request->filled('branch_id')) {
            $requested = (int) $request->input('branch_id');

            return $query->whereIn('leases.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));
        }

        return $query->whereIn('leases.branch_id', $visibleBranchIds);
    }

    private function row(ManagementFee $row): array
    {
        return [
            'id' => $row->id,
            'lease' => $row->lease->only(['id', 'lease_reference']),
            'agreement_reference' => $row->agreement_reference,
            'rate_type' => $row->rate_type?->value,
            'rate_snapshot' => $row->rate_snapshot,
            'fixed_amount_snapshot' => $row->fixed_amount_snapshot,
            'period_month' => $row->period_month->format('Y-m'),
            'computed_amount' => $row->computed_amount,
            'status' => $row->status->value,
            'voided_at' => $row->voided_at?->toISOString(),
            'void_reason' => $row->void_reason,
        ];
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
