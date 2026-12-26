<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Controllers;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Enums\PayoutStatus;
use App\Domains\Finance\Http\Requests\MarkPayoutPaidRequest;
use App\Domains\Finance\Http\Requests\VoidPayoutRequest;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Policies\OwnerPayoutPolicy;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W4 — the STAFF owner-payout surface (BR-75/77): branch-scoped reads
 * (payouts carry their own branch_id — the index scopes it against the
 * BranchAccess allow-list), the calculated → approved → paid walk and
 * the void via PayoutCalculator (the four-eyes permission check is in
 * the SERVICE — its ValidationException bubbles as 422), and statement
 * generation (policy-mapped to `view`: `view finance` or `approve
 * payouts` — see `04` §B/E).
 *
 * `markPaid`/`void` have no dedicated policy actions — both map to
 * OwnerPayoutPolicy::approve (`approve payouts`), per the plan's
 * documented mapping.
 */
final class OwnerPayoutController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view finance') || $user->can('approve payouts');
        abort_unless($canView, 403);

        $branchAccess = app(BranchAccess::class);
        $visibleBranchIds = $branchAccess->branchIdsFor($user, $workspace->id);

        $payouts = OwnerPayout::query()
            ->with(['branch:id,name', 'lease:id,lease_reference,branch_id'])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('owner_payouts.branch_id', $visibleBranchIds))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('owner_payouts.branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('owner_payouts.branch_id', $requested);
            })
            ->when($request->filled('lease_id'), fn (Builder $q) => $q->where('owner_payouts.lease_id', (int) $request->input('lease_id')))
            ->when($request->filled('status') && in_array($request->string('status')->toString(), array_column(PayoutStatus::cases(), 'value'), true), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('period_month'), fn (Builder $q) => $q->whereDate('period_month', $request->string('period_month')->toString().'-01'))
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where('payout_reference', $op, $like);
            })
            ->orderByDesc('owner_payouts.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Finance/Payouts/Index', [
            'payouts' => [
                'data' => collect($payouts->items())->map(fn (OwnerPayout $row): array => $this->row($row)),
                'current_page' => $payouts->currentPage(),
                'last_page' => $payouts->lastPage(),
                'total' => $payouts->total(),
                'per_page' => $payouts->perPage(),
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
            'filters' => [
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
                'lease_id' => $request->filled('lease_id') ? (int) $request->input('lease_id') : null,
                'status' => $request->string('status')->toString() ?: null,
                'period_month' => $request->string('period_month')->toString() ?: null,
                'q' => $request->string('q')->toString() ?: null,
            ],
        ]);
    }

    public function show(Request $request, OwnerPayout $ownerPayout): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new OwnerPayoutPolicy)->view($user, $ownerPayout, $workspace), 404);

        $ownerPayout->load(['branch:id,name', 'lease:id,lease_reference']);
        $ownerPayout->load(['items:id,owner_payout_id,lease_id,payment_id,management_fee_id,item_type,amount,description']);
        $ownerPayout->load(['statusHistory:id,owner_payout_id,from_status,to_status,actor_id,reason,created_at']);

        return Inertia::render('Finance/Payouts/Show', [
            'payout' => $this->detail($ownerPayout),
        ]);
    }

    /**
     * calculated → approved. The policy denies callers without
     * `approve payouts` (404) and the SERVICE re-checks the four-eyes
     * permission (422) — a refused state walk is a 422, never a 500.
     */
    public function approve(Request $request, OwnerPayout $ownerPayout, PayoutCalculator $payouts): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new OwnerPayoutPolicy)->approve($user, $ownerPayout, $workspace), 404);

        $payouts->approve($ownerPayout, $user);

        $this->broadcastResourceChanged('finance', 'updated', $ownerPayout->id, $ownerPayout->workspace_id);

        return back()->with('success', __('finance.payouts.approved'));
    }

    /**
     * approved → paid, stamping the bank transfer reference.
     */
    public function markPaid(MarkPayoutPaidRequest $request, OwnerPayout $ownerPayout, PayoutCalculator $payouts): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new OwnerPayoutPolicy)->approve($user, $ownerPayout, $workspace), 404);

        $payouts->markPaid($ownerPayout, $user, $request->string('bank_reference')->toString());

        $this->broadcastResourceChanged('finance', 'updated', $ownerPayout->id, $ownerPayout->workspace_id);

        return back()->with('success', __('finance.payouts.marked_paid'));
    }

    /**
     * Void from calculated/approved (mandatory reason). A PAID payout is
     * locked history — the service refuses (422).
     */
    public function void(VoidPayoutRequest $request, OwnerPayout $ownerPayout, PayoutCalculator $payouts): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new OwnerPayoutPolicy)->approve($user, $ownerPayout, $workspace), 404);

        $payouts->void($ownerPayout, $user, (string) $request->input('reason'));

        $this->broadcastResourceChanged('finance', 'updated', $ownerPayout->id, $ownerPayout->workspace_id);

        return back()->with('success', __('finance.payouts.voided'));
    }

    /**
     * Generate the anonymised statement PDF as a file item owned by the
     * payout. Policy-mapped to `view` (`view finance` or `approve
     * payouts`) per `04` §B.
     */
    public function generateStatement(Request $request, OwnerPayout $ownerPayout, PayoutCalculator $payouts): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new OwnerPayoutPolicy)->view($user, $ownerPayout, $workspace), 404);

        $payouts->generateStatement($ownerPayout, $user);

        $this->broadcastResourceChanged('finance', 'updated', $ownerPayout->id, $ownerPayout->workspace_id);

        return back()->with('success', __('finance.payouts.statement_generated'));
    }

    private function row(OwnerPayout $row): array
    {
        return [
            'id' => $row->id,
            'payout_reference' => $row->payout_reference,
            'period_month' => $row->period_month->format('Y-m'),
            'status' => $row->status->value,
            'gross_rent' => $row->gross_rent,
            'fees_total' => $row->fees_total,
            'net_amount' => $row->net_amount,
            'approved_at' => $row->approved_at?->toISOString(),
            'paid_at' => $row->paid_at?->toDateString(),
            'branch' => $row->branch->only(['id', 'name']),
            'lease' => $row->lease->only(['id', 'lease_reference']),
            'owner_profile' => ['id' => $row->owner_profile_id],
        ];
    }

    private function detail(OwnerPayout $payout): array
    {
        return [
            ...$this->row($payout),
            'items' => $payout->items->map(fn ($item): array => [
                'id' => $item->id,
                'item_type' => $item->item_type->value,
                'amount' => $item->amount,
                'description' => $item->description,
                'payment_id' => $item->payment_id,
                'management_fee_id' => $item->management_fee_id,
            ])->all(),
            'status_history' => $payout->statusHistory->map(fn ($entry): array => [
                'id' => $entry->id,
                'from_status' => $entry->from_status,
                'to_status' => $entry->to_status,
                'actor_id' => $entry->actor_id,
                'reason' => $entry->reason,
                'created_at' => $entry->created_at?->toISOString(),
            ])->all(),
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
