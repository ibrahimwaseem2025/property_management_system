<?php

declare(strict_types=1);

namespace App\Domains\Finance\Console;

use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Users\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * The month-end walk: calculate the owner payout for every ACTIVE lease
 * for the given (default: previous) month. Payouts land `calculated` and
 * wait for the Branch Manager's approval. Empty periods, missing fee
 * rows and locked periods skip honestly — the report carries the count.
 */
#[Signature('finance:calculate-payouts {--period=} {--dry-run}')]
#[Description('Calculate owner payouts for a month across every active lease.')]
class CalculatePayouts extends Command
{
    public function handle(PayoutCalculator $calculator): int
    {
        $period = (string) ($this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m'));
        $dryRun = (bool) $this->option('dry-run');

        $leases = Lease::query()
            ->withoutGlobalScope('workspace')
            ->where('status', LeaseStatus::Active->value)
            ->get();

        $calculated = 0;
        $skipped = 0;
        $systemActor = User::query()->where('is_super_admin', true)->first();

        foreach ($leases as $lease) {
            if ($dryRun) {
                $this->line("[dry-run] lease {$lease->lease_reference} — period {$period}");

                continue;
            }

            try {
                $calculator->calculate($lease, $period, $systemActor);
                $calculated++;
            } catch (ValidationException $exception) {
                $skipped++;
                $this->line("[skipped] lease {$lease->lease_reference}: {$exception->getMessage()}");
            }
        }

        $this->info('Calculated '.$calculated.' payout(s), skipped '.$skipped.' for '.$period.'.');

        return self::SUCCESS;
    }
}
