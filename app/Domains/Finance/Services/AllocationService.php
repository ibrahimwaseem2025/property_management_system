<?php

declare(strict_types=1);

namespace App\Domains\Finance\Services;

use App\Domains\Finance\Enums\PaymentAllocationStatus;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Enums\RentScheduleStatus;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\PaymentAllocation;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * AllocationService — the only writer of payment_allocations and the only
 * deriver of schedule settlement status (BR-72/73). Both caps are checked
 * INSIDE one transaction after row locks: Σ new allocations ≤ the
 * payment's unallocated remainder, and per schedule Σ active allocations
 * + new ≤ the schedule amount. A refused plan rolls back whole — nothing
 * partial ever persists.
 *
 * Reversal is a soft flip (status=reversed + actor + moment) — the row
 * stays as the audit trail — and the schedule re-derives on every
 * mutation. The auto-plan walks the lease's open schedules oldest-due
 * first. All arithmetic is bcmath at 2dp — no float drift.
 */
class AllocationService
{
    /**
     * Allocate a payment across rent schedules. An explicit plan maps
     * schedule ids to amounts; an empty plan auto-allocates oldest-due
     * first until the receipt is exhausted. Returns the allocation rows
     * (active).
     *
     * @param  array<int, string|float|int>  $plan
     * @return list<PaymentAllocation>
     *
     * @throws ValidationException a cap is exceeded, a plan entry is
     *                             non-positive, or the payment is not allocatable
     */
    public function allocate(Payment $payment, User $actor, array $plan = []): array
    {
        if ($payment->type !== PaymentType::Payment) {
            throw ValidationException::withMessages(['type' => 'Only a plain receipt can be allocated.']);
        }

        return DB::transaction(function () use ($payment, $plan): array {
            // Lock the receipt and the lease's open schedules — concurrent
            // allocators serialize on these rows (SQLite serializes
            // writers; PostgreSQL takes the row locks here).
            /** @var Payment $payment */
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            $openSchedules = RentSchedule::query()
                ->where('lease_id', $payment->lease_id)
                ->open()
                ->byDueDate()
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // The auto-plan walks its OWN budget: the plan is validated
            // against the payment's full remainder below (one shared
            // variable would make the create loop start from the plan's
            // already-consumed zero).
            $planBudget = $this->availableAmount($payment);

            $planned = $plan;
            if ($planned === []) {
                // Oldest-due-first auto plan within the remaining amount.
                $planned = [];
                foreach ($openSchedules as $schedule) {
                    $room = $this->roomOnSchedule($schedule);
                    if (bccomp($room, '0', 2) === 0 || bccomp($planBudget, '0', 2) === 0) {
                        continue;
                    }
                    $slice = bccomp($planBudget, $room, 2) <= 0 ? $planBudget : $room;
                    $planned[$schedule->id] = $slice;
                    $planBudget = bcsub($planBudget, $slice, 2);
                }
            }

            $remaining = $this->availableAmount($payment);

            $created = [];
            foreach ($planned as $scheduleId => $amount) {
                $amount = (string) $amount;

                if (bccomp($amount, '0', 2) <= 0) {
                    throw ValidationException::withMessages(['amount' => 'An allocation amount must be greater than zero.']);
                }

                /** @var RentSchedule|null $schedule */
                $schedule = $openSchedules->get((int) $scheduleId)
                    ?? RentSchedule::query()->whereKey((int) $scheduleId)->lockForUpdate()->first();

                if ($schedule === null || $schedule->status === RentScheduleStatus::Void) {
                    throw ValidationException::withMessages(['schedule' => 'Allocations may only target an open schedule.']);
                }

                if (bccomp($amount, $remaining, 2) > 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'The plan exceeds the payment\'s unallocated remainder (BR-72).',
                    ]);
                }

                $room = $this->roomOnSchedule($schedule);
                if (bccomp($amount, $room, 2) > 0) {
                    throw ValidationException::withMessages([
                        'amount' => 'A receipt cannot exceed the outstanding amount of its charge (BR-72).',
                    ]);
                }

                $created[] = PaymentAllocation::query()->create([
                    'workspace_id' => $payment->workspace_id,
                    'payment_id' => $payment->id,
                    'rent_schedule_id' => $schedule->id,
                    'amount' => $amount,
                    'status' => PaymentAllocationStatus::Active,
                ]);

                $remaining = bcsub($remaining, $amount, 2);
                $this->deriveScheduleStatus($schedule);
            }

            return $created;
        });
    }

    /**
     * Soft-reverse one allocation: the row flips to `reversed` with the
     * actor and the moment and REMAINS; the schedule re-derives.
     *
     * @throws ValidationException already reversed, or no reason
     */
    public function reverseAllocation(PaymentAllocation $allocation, User $actor, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reversal requires a reason.']);
        }

        DB::transaction(function () use ($allocation, $actor): void {
            /** @var PaymentAllocation $allocation */
            $allocation = PaymentAllocation::query()->whereKey($allocation->id)->lockForUpdate()->firstOrFail();

            if ($allocation->status !== PaymentAllocationStatus::Active) {
                throw ValidationException::withMessages(['status' => 'The allocation has already been reversed.']);
            }

            $allocation->forceFill([
                'status' => PaymentAllocationStatus::Reversed,
                'reversed_at' => now(),
                'reversed_by_user_id' => $actor->id,
            ])->save();

            if ($allocation->rent_schedule_id !== null) {
                $schedule = RentSchedule::query()->whereKey($allocation->rent_schedule_id)->lockForUpdate()->first();
                if ($schedule !== null) {
                    $this->deriveScheduleStatus($schedule);
                }
            }
        });
    }

    /**
     * Reverse every ACTIVE allocation of a payment (the payment-level
     * reversal walk — PaymentRecorder::reverse rides this).
     */
    public function reverseAllForPayment(Payment $payment, User $actor, string $reason): int
    {
        $reversed = 0;
        foreach ($payment->allocations()->where('status', PaymentAllocationStatus::Active->value)->get() as $allocation) {
            $this->reverseAllocation($allocation, $actor, $reason);
            $reversed++;
        }

        return $reversed;
    }

    /**
     * The payment's unallocated remainder (active allocations only).
     */
    public function availableAmount(Payment $payment): string
    {
        $allocated = (string) $payment->allocations()
            ->where('status', PaymentAllocationStatus::Active->value)
            ->sum('amount');

        return bcsub($payment->amount, $allocated, 2);
    }

    /**
     * Room left on a schedule: amount − Σ active allocations.
     */
    private function roomOnSchedule(RentSchedule $schedule): string
    {
        $allocated = (string) $schedule->allocations()
            ->where('status', PaymentAllocationStatus::Active->value)
            ->sum('amount');

        return bcsub($schedule->amount, $allocated, 2);
    }

    /**
     * BR-73 — the schedule's status is DERIVED: settled when Σ active
     * allocations cover the amount, partial in between, pending at zero.
     */
    private function deriveScheduleStatus(RentSchedule $schedule): void
    {
        $covered = (string) $schedule->allocations()
            ->where('status', PaymentAllocationStatus::Active->value)
            ->sum('amount');

        $status = match (true) {
            bccomp($covered, $schedule->amount, 2) >= 0 => RentScheduleStatus::Settled,
            bccomp($covered, '0', 2) > 0 => RentScheduleStatus::Partial,
            default => RentScheduleStatus::Pending,
        };

        $schedule->forceFill([
            'status' => $status,
            'settled_at' => $status === RentScheduleStatus::Settled ? now() : null,
        ])->save();
    }
}
