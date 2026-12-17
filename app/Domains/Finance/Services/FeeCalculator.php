<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Finance\Enums\ManagementFeeStatus;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Finance\Models\Payment;
use App\Domains\Leases\Models\Lease;
use App\Domains\Property\Enums\AgreementFeeType;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Users\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * FeeCalculator — BR-75 with U5 teeth: the fee rule lives on the
 * property's ACTIVE management agreement (percentage of the period's net
 * cash receipts, or a fixed monthly amount) and is SNAPSHOTTED onto the
 * fee row at calculation time. There is NO universal commission and NO
 * settings fallback — a missing or fee-less agreement is an explicit 422.
 *
 * The percentage base is the period's NET cash received: receipts paid in
 * the month minus reversal rows whose PARENT was paid in the month (a
 * reversal belongs to the period of what it corrects). Refunds are
 * deposit settlements, not rent — they never enter the fee base.
 *
 * One ACTIVE fee per (lease, period) — the partial unique referees;
 * void+recalculate is the correction walk.
 */
class FeeCalculator
{
    /**
     * Calculate the management fee for one lease-period.
     *
     * @param  string  $periodMonth  `YYYY-MM`
     *
     * @throws ValidationException no usable agreement, or an active fee already exists
     */
    public function calculate(Lease $lease, string $periodMonth, User $actor): ManagementFee
    {
        $period = $this->resolvePeriod($periodMonth);

        $exists = ManagementFee::query()
            ->where('lease_id', $lease->id)
            ->whereDate('period_month', $period->toDateString())
            ->where('status', ManagementFeeStatus::Active->value)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'period_month' => 'An active fee already exists for this period — void it before recalculating.',
            ]);
        }

        $agreement = $this->activeAgreement($lease, $period);

        $netCash = $this->netCashReceived($lease, $period);

        [$rateType, $rateSnapshot, $fixedSnapshot, $computed] = match ($agreement->fee_type) {
            AgreementFeeType::Percentage => [
                AgreementFeeType::Percentage,
                $agreement->fee_value,
                null,
                bcmul($netCash, bcdiv((string) $agreement->fee_value, '100', 4), 2),
            ],
            AgreementFeeType::FixedAmount => [
                AgreementFeeType::FixedAmount,
                null,
                $agreement->fee_value,
                $this->quantize((string) $agreement->fee_value),
            ],
            // Unreachable — activeAgreement() refuses fee-less mandates;
            // the arm keeps the match exhaustive for the nullable enum.
            null => throw ValidationException::withMessages([
                'agreement' => 'No active management agreement with a fee rule exists for this property — the fee cannot default (U5).',
            ]),
        };

        try {
            return DB::transaction(function () use ($lease, $actor, $period, $agreement, $rateType, $rateSnapshot, $fixedSnapshot, $computed): ManagementFee {
                return ManagementFee::query()->create([
                    'workspace_id' => $lease->workspace_id,
                    'lease_id' => $lease->id,
                    'property_management_agreement_id' => $agreement->id,
                    'agreement_reference' => $agreement->agreement_reference,
                    'rate_type' => $rateType,
                    'rate_snapshot' => $rateSnapshot,
                    'fixed_amount_snapshot' => $fixedSnapshot,
                    'period_month' => $period->toDateString(),
                    'computed_amount' => $computed,
                    'status' => ManagementFeeStatus::Active,
                    'calculated_by_user_id' => $actor->id,
                ]);
            });
        } catch (QueryException $exception) {
            // One active row per (lease, period) — the partial unique index
            // (or a racing writer) fired; surface the friendly 422.
            if (str_contains($exception->getMessage(), 'management_fees_one_active_per_period')
                || (str_contains($exception->getMessage(), 'UNIQUE constraint failed')
                    && str_contains($exception->getMessage(), 'period_month'))) {
                throw ValidationException::withMessages([
                    'period_month' => 'An active fee already exists for this period — void it before recalculating.',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * Void an active fee row (mandatory reason) — the recompute trail.
     */
    public function voidFee(ManagementFee $fee, User $actor, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Voiding a fee requires a reason.']);
        }

        if ($fee->status !== ManagementFeeStatus::Active) {
            throw ValidationException::withMessages(['status' => 'The fee is already void.']);
        }

        $fee->forceFill([
            'status' => ManagementFeeStatus::Void,
            'voided_at' => now(),
            'void_reason' => $reason,
        ])->save();
    }

    /**
     * Void + recompute in one walk.
     */
    public function recalculate(Lease $lease, string $periodMonth, User $actor): ManagementFee
    {
        $active = ManagementFee::query()
            ->where('lease_id', $lease->id)
            ->whereDate('period_month', $this->resolvePeriod($periodMonth)->toDateString())
            ->where('status', ManagementFeeStatus::Active->value)
            ->first();

        if ($active !== null) {
            $this->voidFee($active, $actor, 'Recalculated');
        }

        return $this->calculate($lease, $periodMonth, $actor);
    }

    /**
     * The period's NET cash received (cash basis, UD-03): receipts paid in
     * the month minus reversal rows correcting receipts OF that month (a
     * reversal belongs to the period of its parent payment — the
     * correction may be recorded days later).
     */
    public function netCashReceived(Lease $lease, Carbon $period): string
    {
        $from = $period->copy()->startOfMonth()->toDateString();
        $to = $period->copy()->endOfMonth()->toDateString();

        $receipts = (string) Payment::query()
            ->where('workspace_id', $lease->workspace_id)
            ->where('lease_id', $lease->id)
            ->where('type', PaymentType::Payment->value)
            ->whereDate('paid_at', '>=', $from)
            ->whereDate('paid_at', '<=', $to)
            ->sum('amount');

        $reversals = (string) Payment::query()
            ->where('workspace_id', $lease->workspace_id)
            ->where('lease_id', $lease->id)
            ->where('type', PaymentType::Reversal->value)
            ->whereHas('parent', fn ($query) => $query->whereDate('paid_at', '>=', $from)
                ->whereDate('paid_at', '<=', $to))
            ->sum('amount');

        return bcsub($receipts, $reversals, 2);
    }

    /**
     * The property's active, fee-authoritative mandate covering the
     * period — U5: no universal commission, no fallback.
     *
     * @throws ValidationException none exists
     */
    private function activeAgreement(Lease $lease, Carbon $period): PropertyManagementAgreement
    {
        $agreement = PropertyManagementAgreement::query()
            ->where('workspace_id', $lease->workspace_id)
            ->where('property_id', $lease->property_id)
            ->where('status', 'active')
            ->whereDate('effective_from', '<=', $period->copy()->endOfMonth()->toDateString())
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $period->copy()->startOfMonth()->toDateString()))
            ->orderByDesc('effective_from')
            ->first();

        if ($agreement === null || $agreement->fee_type === null || $agreement->fee_value === null) {
            throw ValidationException::withMessages([
                'agreement' => 'No active management agreement with a fee rule exists for this property — the fee cannot default (U5).',
            ]);
        }

        return $agreement;
    }

    private function resolvePeriod(string $periodMonth): Carbon
    {
        try {
            return Carbon::createFromFormat('Y-m-d', $periodMonth.'-01')->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['period_month' => 'The period must be YYYY-MM.']);
        }
    }

    private function quantize(string $amount): string
    {
        return bcadd($amount, '0', 2);
    }
}
