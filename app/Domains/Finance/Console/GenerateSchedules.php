<?php

declare(strict_types=1);

namespace App\Domains\Finance\Console;

use App\Domains\Finance\Services\ScheduleGenerator;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Users\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The rolling scheduler's top-up walk: every ACTIVE lease gets its live
 * term schedules ensured through the horizon (config
 * `finance.schedule_horizon_months`). Idempotent — settled and voided
 * periods are never regenerated; the partial unique index is the backstop.
 */
#[Signature('finance:generate-schedules {--horizon=} {--dry-run}')]
#[Description('Ensure rent schedules exist through the rolling horizon for every active lease.')]
class GenerateSchedules extends Command
{
    public function handle(ScheduleGenerator $generator): int
    {
        $horizon = (int) ($this->option('horizon') ?: config('finance.schedule_horizon_months', 3));
        $dryRun = (bool) $this->option('dry-run');

        $leases = Lease::query()
            ->withoutGlobalScope('workspace')
            ->where('status', LeaseStatus::Active->value)
            ->get();

        $created = 0;
        $systemActor = User::query()->where('is_super_admin', true)->first();

        foreach ($leases as $lease) {
            if ($dryRun) {
                $this->line("[dry-run] lease {$lease->lease_reference} — horizon {$horizon}m");

                continue;
            }

            $created += $generator->generateRolling($lease, $systemActor, $horizon);
        }

        $this->info(($dryRun ? '[dry-run] would create ' : 'Created ').$created.' schedule row(s) across '.$leases->count().' active lease(s).');

        return self::SUCCESS;
    }
}
