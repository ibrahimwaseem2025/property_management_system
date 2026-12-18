<?php

declare(strict_types=1);

use App\Domains\Finance\Enums\RentScheduleStatus;
use App\Domains\Finance\Enums\ScheduleChargeKind;
use App\Domains\Finance\Enums\ScheduleSource;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Finance\Services\ScheduleGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * Phase R7 — the rent schedule generation table (FINAL-INTEGRATED-SCHEMA
 * §7 analogue, BR-70: charges generated from the lease — the advance and
 * one monthly rent per month of the term).
 *
 * The generator rides the R6 activation transaction (deviation R6-D1's
 * documented seam): an advance schedule (when advance_amount > 0) plus one
 * `monthly_rent` schedule per term month, due on the lease's start day —
 * clamped to the month's real length for short months (Feb) and leap
 * years. `period_month` is always the first of the month.
 *
 * Uniqueness: ONE LIVE schedule per (lease, period, charge kind) — a
 * PARTIAL unique index (status <> void, both engines) so the mandated
 * void+recreate correction path is possible while duplicate live periods
 * are refused at the DB level. The charge kind in the key is the
 * lease_charges precedent (the advance and the first monthly rent
 * coexist in the start month). Settled/voided periods are never
 * regenerated.
 */
beforeEach(function () {
    $this->bundle = financeActiveLease();
    $this->lease = $this->bundle['lease'];
    $this->staff = $this->bundle['staff'];
    $this->monthly = $this->bundle['monthlySchedules'];
    $this->generator = app(ScheduleGenerator::class);
});

it('generates the advance and one monthly schedule per term month on activation', function () {
    // Activation already ran inside financeActiveLease().
    $schedules = $this->lease->schedules()->orderBy('period_month')->get();

    // 12 term months + 1 advance (advance_amount = 15000).
    expect($schedules)->toHaveCount(13)
        ->and($schedules->where('charge_kind', ScheduleChargeKind::MonthlyRent))->toHaveCount(12)
        ->and($schedules->where('charge_kind', ScheduleChargeKind::AdvanceRent))->toHaveCount(1);

    foreach ($schedules as $schedule) {
        expect($schedule->status)->toBe(RentScheduleStatus::Pending)
            ->and($schedule->generated_from)->toBe(ScheduleSource::Activation)
            ->and(Carbon::parse($schedule->period_month)->isSameDay(Carbon::parse($schedule->period_month)->startOfMonth()))->toBeTrue();
    }
});

it('distinguishes the advance row from the first monthly row (same month, two charge kinds)', function () {
    $firstMonth = $this->monthly[0]->period_month->toDateString();
    $rows = $this->lease->schedules()->whereDate('period_month', $firstMonth)->orderBy('charge_kind')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->first()->charge_kind)->toBe(ScheduleChargeKind::AdvanceRent)
        ->and($rows->last()->charge_kind)->toBe(ScheduleChargeKind::MonthlyRent)
        // Both are due on the lease's start date.
        ->and($rows->every(fn ($row) => $row->due_date->equalTo($this->lease->start_date)))->toBeTrue();
});

it('computes due dates on the table: start day clamped for short months and leap years', function (): void {
    // The computation core — 2026 is NOT a leap year, 2028 IS.
    $table = [
        // [period month, start day, expected due date]
        ['2026-01-01', 31, '2026-01-31'],
        ['2026-02-01', 31, '2026-02-28'],   // short month clamp (no Feb 31)
        ['2026-03-01', 31, '2026-03-31'],
        ['2028-02-01', 31, '2028-02-29'],   // leap year keeps Feb 29
        ['2026-04-01', 31, '2026-04-30'],   // 30-day month clamp
        ['2027-02-01', 15, '2027-02-15'],   // mid-month days pass through
    ];

    foreach ($table as [$periodMonth, $day, $expected]) {
        $due = ScheduleGenerator::monthlyDueDate(Carbon::parse($periodMonth), $day);
        expect($due->toDateString())->toBe($expected, "period {$periodMonth} day {$day}");
    }
});

it('walks an end-of-month-start lease through a real activation with clamped due dates', function () {
    // A month-END start (the 31st scenario): the first month is due on the
    // start date itself; the NEXT month's due date clamps into the month's
    // real length.
    $endOfMonth = now()->addMonthNoOverflow()->endOfMonth()->toDateString();
    $bundle = financeActiveLease(['startDate' => $endOfMonth, 'durationMonths' => 3]);

    $firstDue = $bundle['monthlySchedules'][0]->due_date;
    $secondDue = $bundle['monthlySchedules'][1]->due_date;

    expect($firstDue->toDateString())->toBe($endOfMonth)
        // The clamp: month 2 is due on the same day-number, clamped into
        // that month's real length (a 31st start → 28th/29th/30th).
        ->and($secondDue->day)->toBe(min((int) $firstDue->format('d'), $secondDue->daysInMonth))
        ->and($secondDue->month)->toBe($firstDue->copy()->addMonthNoOverflow()->month);
});

it('skips the advance schedule when the lease carries no advance', function () {
    $bundle = financeActiveLease(['advanceAmount' => '0.00', 'durationMonths' => 3]);

    expect($bundle['lease']->schedules()->count())->toBe(3)
        ->and($bundle['advanceSchedule'])->toBeNull();
});

it('never regenerates a period that already has a live schedule (idempotent re-run)', function () {
    $before = $this->lease->schedules()->count();

    $created = $this->generator->generateRolling($this->lease, $this->staff, 6);

    expect($created)->toBe(0)
        ->and($this->lease->schedules()->count())->toBe($before);
});

it('never regenerates a settled period when the rolling horizon advances', function () {
    // Settle the first monthly row by hand (the way AllocationService
    // would leave it), then re-run the rolling generator.
    $first = $this->monthly[0];
    $first->forceFill(['status' => RentScheduleStatus::Settled, 'settled_at' => now()])->save();

    $created = $this->generator->generateRolling($this->lease, $this->staff, 24);

    expect($created)->toBe(0)
        ->and($this->lease->schedules()->where('charge_kind', 'monthly_rent')->whereDate('period_month', $first->period_month->toDateString())->count())->toBe(1);
});

it('voids a pending schedule with a reason and recreates the period once', function () {
    $second = $this->monthly[1];

    $this->generator->voidSchedule($second, $this->staff, 'Client renegotiated the start month');

    expect($second->refresh()->status)->toBe(RentScheduleStatus::Void)
        ->and($second->voided_at)->not->toBeNull()
        ->and($second->void_reason)->toContain('renegotiated');

    // A voided period may be recreated (partial unique allows it).
    $created = $this->generator->generateRolling($this->lease, $this->staff, 24);
    expect($created)->toBeGreaterThanOrEqual(1)
        ->and($this->lease->schedules()->whereDate('period_month', $second->period_month->toDateString())->count())->toBe(2);
});

it('refuses voiding a settled schedule (money already moved)', function () {
    $first = $this->monthly[0];
    $first->forceFill(['status' => RentScheduleStatus::Settled, 'settled_at' => now()])->save();

    expect(fn () => $this->generator->voidSchedule($first, $this->staff, 'mistake'))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces the one-live-period-per-month unique at the database level', function () {
    // Two live monthly rows for the same (lease, period) — a direct insert
    // must hit the partial unique index (R6's BR-54 pattern: enforced on
    // pg AND the SQLite test driver).
    $third = $this->monthly[2];

    expect(fn () => RentSchedule::query()->create([
        'workspace_id' => $this->lease->workspace_id,
        'lease_id' => $this->lease->id,
        'period_month' => $third->period_month->toDateString(),
        'due_date' => $third->due_date->toDateString(),
        'amount' => '15000.00',
        'charge_kind' => ScheduleChargeKind::MonthlyRent,
        'status' => RentScheduleStatus::Pending,
        'generated_from' => ScheduleSource::Scheduler,
    ]))->toThrow(QueryException::class);

    // But a second row after voiding the live one is legal.
    $third->forceFill(['status' => RentScheduleStatus::Void, 'voided_at' => now(), 'void_reason' => 'test'])->save();

    $row = RentSchedule::query()->create([
        'workspace_id' => $this->lease->workspace_id,
        'lease_id' => $this->lease->id,
        'period_month' => $third->period_month->toDateString(),
        'due_date' => $third->due_date->toDateString(),
        'amount' => '15000.00',
        'charge_kind' => ScheduleChargeKind::MonthlyRent,
        'status' => RentScheduleStatus::Pending,
        'generated_from' => ScheduleSource::Scheduler,
    ]);
    expect($row->exists)->toBeTrue();
});
