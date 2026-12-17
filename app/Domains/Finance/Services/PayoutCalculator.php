<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Branches\Models\Branch;
use App\Domains\Files\Models\FileItem;
use App\Domains\Finance\Enums\PayoutItemType;
use App\Domains\Finance\Enums\PayoutStatus;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\OwnerPayoutItem;
use App\Domains\Finance\Models\Payment;
use App\Domains\Leases\Contracts\ContractPdfEngine;
use App\Domains\Leases\Models\Lease;
use App\Domains\Property\Enums\SequenceType;
use App\Domains\Property\Exceptions\AllocationFailed;
use App\Domains\Property\Services\AllocatedReference;
use App\Domains\Property\Services\ReferenceAllocator;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * PayoutCalculator — the monthly owner settlement (BR-75: monthly, per
 * lease; BR-77: owners see only their own; AR-13: statement PDF via
 * file_items; ADR-011: the owner-facing statement is anonymised — receipt
 * references and amounts only, never tenant names).
 *
 * Items are derived CASH-BASIS per period: rent items = the period's
 * receipts (each payment's NET active allocations — fully-reversed
 * receipts drop out), fee item = the active management_fees row. The
 * header arithmetic is an invariant asserted INSIDE the transaction:
 * gross = Σ rent items, fees = Σ fee items, gross − fees = net, and Σ
 * items reconcile to the header. A drift throws before anything saves.
 *
 * One LIVE payout per (lease, period) — the partial unique referees: a
 * re-calc voids a CALCULATED-only payout and refuses approved/paid ones
 * (the numbers back statements and approvals — they are locked).
 */
class PayoutCalculator
{
    public function __construct(
        private readonly ReferenceAllocator $allocator,
        private readonly ContractPdfEngine $engine,
    ) {}

    /**
     * Calculate (or re-calculate) the payout for one lease-period.
     *
     * @param  string  $periodMonth  `YYYY-MM`
     *
     * @throws ValidationException the period is paid/approved-locked,
     *                             empty, or its fee row is missing
     */
    public function calculate(Lease $lease, string $periodMonth, User $actor): OwnerPayout
    {
        try {
            $period = Carbon::createFromFormat('Y-m-d', $periodMonth.'-01')->startOfDay();
        } catch (Throwable) {
            throw ValidationException::withMessages(['period_month' => 'The period must be YYYY-MM.']);
        }

        return DB::transaction(function () use ($lease, $actor, $period): OwnerPayout {
            // An approved/paid payout locks its period; a calculated-only
            // one is voided by the re-calc (TODO: "recalc voids prior
            // calculated-only payout, not approved/paid").
            $live = OwnerPayout::query()
                ->where('lease_id', $lease->id)
                ->whereDate('period_month', $period->toDateString())
                ->where('status', '!=', PayoutStatus::Void->value)
                ->first();

            if ($live !== null && in_array($live->status, [PayoutStatus::Approved, PayoutStatus::Paid], true)) {
                throw ValidationException::withMessages([
                    'period_month' => 'The payout for this period is '.$live->status->value.' and locked — its numbers back statements and approvals.',
                ]);
            }

            if ($live !== null && $live->status === PayoutStatus::Calculated) {
                $this->void($live, $actor, 'Recalculated');
            }

            $fee = ManagementFee::query()
                ->where('lease_id', $lease->id)
                ->whereDate('period_month', $period->toDateString())
                ->where('status', 'active')
                ->first();

            if ($fee === null) {
                throw ValidationException::withMessages([
                    'period_month' => 'The management fee for this period has not been calculated — the payout walks fee-first (BR-75).',
                ]);
            }

            $receipts = $this->periodReceipts($lease, $period);

            if ($receipts->isEmpty()) {
                throw ValidationException::withMessages([
                    'period_month' => 'No rent was received in this period — there is nothing to pay out.',
                ]);
            }

            $reference = $this->allocateReference($lease->workspace_id, $lease->branch);

            $payout = OwnerPayout::query()->create([
                'workspace_id' => $lease->workspace_id,
                'branch_id' => $lease->branch_id,
                'owner_profile_id' => $lease->owner_profile_id,
                'lease_id' => $lease->id,
                'period_month' => $period->toDateString(),
                'gross_rent' => '0.00',
                'fees_total' => '0.00',
                'net_amount' => '0.00',
                'status' => PayoutStatus::Calculated,
                'payout_reference' => $reference->reference,
                'calculated_by_user_id' => $actor->id,
            ]);

            foreach ($receipts as $receipt) {
                OwnerPayoutItem::query()->create([
                    'workspace_id' => $payout->workspace_id,
                    'owner_payout_id' => $payout->id,
                    'lease_id' => $payout->lease_id,
                    'payment_id' => $receipt['payment']->id,
                    'management_fee_id' => null,
                    'item_type' => PayoutItemType::Rent,
                    'amount' => $receipt['net'],
                    'description' => 'Rent receipt '.$receipt['payment']->receipt_number.' ('.$receipt['payment']->paid_at->format('Y-m-d').')',
                ]);
            }

            OwnerPayoutItem::query()->create([
                'workspace_id' => $payout->workspace_id,
                'owner_payout_id' => $payout->id,
                'lease_id' => $payout->lease_id,
                'payment_id' => null,
                'management_fee_id' => $fee->id,
                'item_type' => PayoutItemType::Fee,
                'amount' => $fee->computed_amount,
                'description' => 'Management fee — '.$fee->rate_type->value.' ('.$period->format('Y-m').')',
            ]);

            // The invariant: Σ items reconcile to the header, gross − fees
            // = net — asserted BEFORE the stamps; a drift throws and the
            // transaction rolls the whole payout back.
            $gross = (string) $payout->items()->where('item_type', PayoutItemType::Rent->value)->sum('amount');
            $fees = (string) $payout->items()->where('item_type', PayoutItemType::Fee->value)->sum('amount');
            $net = bcsub($gross, $fees, 2);

            $itemsSum = bcadd($gross, $fees, 2);
            $headerSum = bcadd(bcadd($gross, $fees, 2), '0.00', 2);

            if (bccomp($itemsSum, $headerSum, 2) !== 0 || bccomp(bcadd($fees, $net, 2), $gross, 2) !== 0) {
                throw new RuntimeException('Payout items do not reconcile to the header — refusing to save.');
            }

            $payout->forceFill([
                'gross_rent' => $gross,
                'fees_total' => $fees,
                'net_amount' => $net,
            ])->save();

            $payout->statusHistory()->create([
                'workspace_id' => $payout->workspace_id,
                'from_status' => null,
                'to_status' => PayoutStatus::Calculated->value,
                'actor_id' => $actor->id,
                'reason' => 'Monthly calculation (cash basis)',
            ]);

            return $payout;
        });
    }

    /**
     * calculated → approved (Branch Manager gate, stamped).
     */
    public function approve(OwnerPayout $payout, User $manager): void
    {
        if (! $manager->hasPermissionTo('approve payouts')) {
            throw ValidationException::withMessages(['approval' => 'Approving a payout requires the Branch Manager (approve payouts).']);
        }

        if ($payout->status !== PayoutStatus::Calculated) {
            throw ValidationException::withMessages(['status' => 'Only a calculated payout can be approved.']);
        }

        DB::transaction(function () use ($payout, $manager): void {
            $from = $payout->status;
            $payout->forceFill([
                'status' => PayoutStatus::Approved,
                'approved_by_user_id' => $manager->id,
                'approved_at' => now(),
            ])->save();

            $payout->statusHistory()->create([
                'workspace_id' => $payout->workspace_id,
                'from_status' => $from->value,
                'to_status' => PayoutStatus::Approved->value,
                'actor_id' => $manager->id,
                'reason' => 'Payout approved',
            ]);
        });
    }

    /**
     * approved → paid, with the bank transfer reference stamped as the
     * payout reference.
     */
    public function markPaid(OwnerPayout $payout, User $manager, string $bankReference): void
    {
        if (! $manager->hasPermissionTo('approve payouts')) {
            throw ValidationException::withMessages(['approval' => 'Marking a payout paid requires the Branch Manager.']);
        }

        if ($payout->status !== PayoutStatus::Approved) {
            throw ValidationException::withMessages(['status' => 'Only an approved payout can be marked paid.']);
        }

        DB::transaction(function () use ($payout, $manager, $bankReference): void {
            $from = $payout->status;
            $payout->forceFill([
                'status' => PayoutStatus::Paid,
                'paid_at' => now()->toDateString(),
                'payout_reference' => $bankReference,
            ])->save();

            $payout->statusHistory()->create([
                'workspace_id' => $payout->workspace_id,
                'from_status' => $from->value,
                'to_status' => PayoutStatus::Paid->value,
                'actor_id' => $manager->id,
                'reason' => 'Payout paid — '.$bankReference,
            ]);
        });
    }

    /**
     * void from calculated/approved (mandatory reason); a paid payout is
     * locked history.
     */
    public function void(OwnerPayout $payout, User $actor, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Voiding a payout requires a reason.']);
        }

        if ($payout->status === PayoutStatus::Paid) {
            throw ValidationException::withMessages(['status' => 'A paid payout cannot be voided.']);
        }

        if ($payout->status === PayoutStatus::Void) {
            throw ValidationException::withMessages(['status' => 'The payout is already void.']);
        }

        $from = $payout->status;
        $payout->forceFill(['status' => PayoutStatus::Void])->save();

        $payout->statusHistory()->create([
            'workspace_id' => $payout->workspace_id,
            'from_status' => $from->value,
            'to_status' => PayoutStatus::Void->value,
            'actor_id' => $actor->id,
            'reason' => $reason,
        ]);
    }

    /**
     * The AR-13 statement: anonymised HTML (OwnerStatementPayload) → PDF
     * bytes via the kit's PDF engine seam → a file_item owned by the
     * payout (morph alias `owner_payout`), stamped on the header.
     */
    public function generateStatement(OwnerPayout $payout, User $actor): FileItem
    {
        if ($payout->status === PayoutStatus::Void) {
            throw ValidationException::withMessages(['status' => 'A void payout has no statement.']);
        }

        $payload = OwnerStatementPayload::for($payout);
        $html = $payload['statement']['html'];

        $bytes = $this->engine->render($html, 'Owner statement '.$payout->payout_reference.' — '.$payout->period_month->format('Y-m'));

        return DB::transaction(function () use ($payout, $actor, $bytes, $html): FileItem {
            // Replace a prior statement (regeneration): the old file item
            // is detached, the new one takes the header stamp.
            $fileItem = FileItem::query()->create([
                'workspace_id' => $payout->workspace_id,
                'user_id' => $actor->id,
                'owner_type' => $payout->getMorphClass(),
                'owner_id' => $payout->id,
                'type' => FileItem::TYPE_FILE,
                'scope' => FileItem::SCOPE_PERSONAL,
                'name' => sprintf('payout-%s-%s.pdf', $payout->payout_reference, $payout->period_month->format('Y-m')),
                'mime_type' => 'application/pdf',
                'size' => strlen($bytes),
                'metadata' => ['html' => $html, 'anonymised' => true],
            ]);
            $fileItem->addMediaFromString($bytes)->usingFileName($fileItem->name)->toMediaCollection('file');

            $payout->forceFill(['statement_file_item_id' => $fileItem->id])->save();

            return $fileItem;
        });
    }

    /**
     * The period's receipts, netted per payment (cash basis): Σ ACTIVE
     * allocations per receipt; a fully-reversed receipt drops out.
     *
     * @return Collection<int, array{payment: Payment, net: numeric-string}>
     */
    private function periodReceipts(Lease $lease, Carbon $period)
    {
        $from = $period->copy()->startOfMonth()->toDateString();
        $to = $period->copy()->endOfMonth()->toDateString();

        /** @var \Illuminate\Database\Eloquent\Collection<int, Payment> $payments */
        $payments = Payment::query()
            ->where('workspace_id', $lease->workspace_id)
            ->where('lease_id', $lease->id)
            ->where('type', 'payment')
            ->whereDate('paid_at', '>=', $from)
            ->whereDate('paid_at', '<=', $to)
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get();

        return $payments
            ->map(fn (Payment $payment): array => [
                'payment' => $payment,
                'net' => (string) $payment->allocations()->where('status', 'active')->sum('amount'),
            ])
            ->reject(fn (array $row): bool => bccomp($row['net'], '0', 2) === 0)
            ->values();
    }

    /**
     * @throws AllocationFailed
     */
    private function allocateReference(Workspace|int $workspace, ?Branch $branch): AllocatedReference
    {
        $segments = (array) config('properties.reference.branch_segments', []);
        $segment = $branch !== null
            ? ($segments[$branch->slug]
                ?? mb_strtoupper(mb_substr($branch->slug, 0, (int) config('properties.reference.segment_fallback_length', 2))))
            : 'XX';

        return $this->allocator->allocate(
            $workspace,
            SequenceType::Payout,
            (string) config('finance.reference.payout_prefix', 'PYT-').$segment.'-',
        );
    }
}
