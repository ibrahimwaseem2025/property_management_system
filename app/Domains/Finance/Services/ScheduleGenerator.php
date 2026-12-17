<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Finance\Enums\RentScheduleStatus;
use App\Domains\Finance\Enums\ScheduleChargeKind;
use App\Domains\Finance\Enums\ScheduleSource;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Leases\Models\Lease;
use App\Domains\Users\Models\User;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * ScheduleGenerator — the exclusive writer of rent_schedules (BR-70: the
 * advance plus one monthly rent per month of the term). Two entry points:
 *
 *  - generateOnActivation() rides the R6 activation transaction (the
 *    documented deviation R6-D1 seam) and lays the FULL term down — the
 *    due-date table is deterministic from the lease's own snapshot, so
 *    generating everything up front keeps BR-70 exact.
 *
 *  - generateRolling() is the scheduler's idempotent top-up: it ensures a
 *    pending schedule exists for every live term month up to a horizon
 *    (config('finance.schedule_horizon_months')), skipping settled/voided
 *    periods (never regenerated) and counting only what it created. The
 *    partial unique index is the backstop either way.
 *
 * Due dates: the lease's start DAY on every period month, clamped to the
 * month's real length (Jan 31 → Feb 28; Feb 29 only in leap years). The
 * first month is due on the start date itself.
 */
class ScheduleGenerator
{
    /**
     * The advance + the full monthly term, laid down inside the caller's
     * activation transaction.
     */
    public function generateOnActivation(Lease $lease, User $actor): void
    {
        if ((float) $lease->advance_amount > 0) {
            RentSchedule::query()->create([
                'workspace_id' => $lease->workspace_id,
                'lease_id' => $lease->id,
                'period_month' => $lease->start_date->copy()->startOfMonth(),
                'due_date' => $lease->start_date->copy(),
                'amount' => $lease->advance_amount,
                'charge_kind' => ScheduleChargeKind::AdvanceRent,
                'status' => RentScheduleStatus::Pending,
                'generated_from' => ScheduleSource::Activation,
            ]);
        }

        $term = $lease->duration_months;
        $startDay = (int) $lease->start_date->format('d');

        for ($monthIndex = 0; $monthIndex < $term; $monthIndex++) {
            $periodMonth = $lease->start_date->copy()->startOfMonth()->addMonthsNoOverflow($monthIndex);

            $dueDate = $monthIndex === 0
                ? $lease->start_date->copy()
                : self::monthlyDueDate($periodMonth, $startDay);

            RentSchedule::query()->create([
                'workspace_id' => $lease->workspace_id,
                'lease_id' => $lease->id,
                'period_month' => $periodMonth,
                'due_date' => $dueDate,
                'amount' => $lease->monthly_rent,
                'charge_kind' => ScheduleChargeKind::MonthlyRent,
                'status' => RentScheduleStatus::Pending,
                'generated_from' => ScheduleSource::Activation,
            ]);
        }
    }

    /**
     * The scheduler's idempotent top-up: ensure a LIVE schedule exists for
     * every term month whose due date falls within the horizon. Returns
     * the number of rows created (settled/voided periods are skipped, not
     * regenerated).
     */
    public function generateRolling(Lease $lease, ?User $actor = null, ?int $horizonMonths = null): int
    {
        $horizon = $horizonMonths ?? (int) config('finance.schedule_horizon_months', 3);
        $horizonEnd = Carbon::now()->startOfMonth()->addMonthsNoOverflow($horizon)->endOfMonth();

        $term = $lease->duration_months;
        $startDay = (int) $lease->start_date->format('d');
        $created = 0;

        for ($monthIndex = 0; $monthIndex < $term; $monthIndex++) {
            $periodMonth = $lease->start_date->copy()->startOfMonth()->addMonthsNoOverflow($monthIndex);
            $dueDate = $monthIndex === 0
                ? $lease->start_date->copy()
                : self::monthlyDueDate($periodMonth, $startDay);

            if ($dueDate->greaterThan($horizonEnd)) {
                break;
            }

            // A VOIDED row does not block recreation — that is the whole
            // point of the correction path (and of the partial unique).
            $exists = RentSchedule::query()
                ->where('lease_id', $lease->id)
                ->whereDate('period_month', $periodMonth->toDateString())
                ->where('charge_kind', ScheduleChargeKind::MonthlyRent->value)
                ->where('status', '!=', RentScheduleStatus::Void->value)
                ->exists();

            if ($exists) {
                continue;
            }

            RentSchedule::query()->create([
                'workspace_id' => $lease->workspace_id,
                'lease_id' => $lease->id,
                'period_month' => $periodMonth,
                'due_date' => $dueDate,
                'amount' => $lease->monthly_rent,
                'charge_kind' => ScheduleChargeKind::MonthlyRent,
                'status' => RentScheduleStatus::Pending,
                'generated_from' => ScheduleSource::Scheduler,
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * The correction path: void a PENDING schedule with a mandatory
     * reason. The period's partial unique frees up, so
     * generateRolling() may recreate it. Settled rows are money already
     * moved — immutable; rows with live allocations must be reversed
     * first (AllocationService re-derives the status).
     *
     * @throws InvalidArgumentException no reason, or the row is settled/void
     */
    public function voidSchedule(RentSchedule $schedule, User $actor, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Voiding a schedule requires a reason.');
        }

        if ($schedule->status === RentScheduleStatus::Settled) {
            throw new InvalidArgumentException('A settled schedule cannot be voided — money already moved; reverse its allocations first.');
        }

        if ($schedule->status === RentScheduleStatus::Void) {
            throw new InvalidArgumentException('The schedule is already void.');
        }

        $schedule->forceFill([
            'status' => RentScheduleStatus::Void,
            'voided_at' => now(),
            'void_reason' => $reason,
        ])->save();
    }

    /**
     * The due-date computation core: the lease's start day clamped onto
     * the period month's real length (short months, leap years).
     */
    public static function monthlyDueDate(Carbon $periodMonth, int $startDay): Carbon
    {
        $due = $periodMonth->copy()->startOfMonth();

        return $due->setDay(min($startDay, $due->daysInMonth));
    }
}
