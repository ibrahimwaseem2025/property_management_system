<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\DepositService;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Leases\Models\Lease;
use Spatie\Permission\PermissionRegistrar;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * FinanceDemoSeeder — the Phase R7 slice of the integrated development
 * dataset (IMPLEMENTATION-ROADMAP §R7/§5): the ACTIVE lease from
 * LeaseDemoSeeder carries real money through the REAL finance walks —
 * the advance receipt, the security-deposit receipt + one deduction, two
 * monthly payments with allocations (one partial), an agreement-driven
 * fee, and the month-1 payout calculated + approved (not yet paid).
 *
 * Prerequisites: LeaseDemoSeeder (the active lease is the subject).
 */
class FinanceDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping FinanceDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        $lease = Lease::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();

        if ($lease === null) {
            $this->command->warn('No active lease; skipping FinanceDemoSeeder. Run LeaseDemoSeeder first.');

            return;
        }

        if ($lease->payments()->exists()) {
            return; // already seeded (idempotent)
        }

        $specialist = User::query()->where('email', 'specialist@example.test')->first();
        $manager = User::query()->where('email', 'manager@example.test')->first();

        if ($specialist === null || $manager === null) {
            $this->command->warn('Staff users missing; skipping FinanceDemoSeeder. Run ProfileDemoSeeder first.');

            return;
        }

        $recorder = app(PaymentRecorder::class);
        $allocations = app(AllocationService::class);
        $deposits = app(DepositService::class);
        $fees = app(FeeCalculator::class);
        $payouts = app(PayoutCalculator::class);

        // 1. The advance receipt, allocated to the advance schedule.
        $advance = $lease->schedules()->where('due_date', $lease->start_date)->orderBy('id')->first();
        try {
            $receipt = $recorder->record($lease, $specialist, [
                'amount' => $lease->advance_amount,
                'method' => PaymentMethod::BankTransfer,
                'paidAt' => $lease->start_date->toDateString(),
                'externalReference' => 'FT-ADV-0001',
                'notes' => 'Advance rent — lease start',
            ]);
            if ($advance !== null) {
                $allocations->allocate($receipt, $specialist, [$advance->id => (string) $lease->advance_amount]);
            }

            // 2. The security-deposit receipt + one §17.5.6 deduction.
            $deposit = $lease->securityDeposit()->sole();
            $deposits->recordMovement($deposit, $specialist, DepositTransactionType::Deposit, (string) $lease->security_deposit_amount, null, 'Bank slip #8812');
            $deposits->recordMovement($deposit, $manager, DepositTransactionType::Deduction, '500.00', 'Minor damages — repainted bedroom wall', null);

            // 3. Two monthly payments with allocations — one partial.
            $monthly = $lease->schedules()
                ->where('generated_from', 'activation')
                ->where('charge_kind', 'monthly_rent')
                ->orderBy('period_month')
                ->orderBy('id')
                ->get();

            $firstMonth = $monthly->get(0);
            $secondMonth = $monthly->get(1);

            if ($firstMonth !== null) {
                $paid = $recorder->record($lease, $specialist, [
                    'amount' => $lease->monthly_rent,
                    'method' => PaymentMethod::BankDeposit,
                    'paidAt' => $firstMonth->due_date->toDateString(),
                    'externalReference' => 'BD-2026-1101',
                    'notes' => 'Month 1 rent — paid in full',
                ]);
                $allocations->allocate($paid, $specialist, [$firstMonth->id => (string) $firstMonth->amount]);
            }

            if ($secondMonth !== null) {
                $partial = $recorder->record($lease, $specialist, [
                    'amount' => '5000.00',
                    'method' => PaymentMethod::Cash,
                    'paidAt' => $secondMonth->due_date->toDateString(),
                    'notes' => 'Month 2 rent — PARTIAL (balance at the counter)',
                ]);
                $allocations->allocate($partial, $specialist, [$secondMonth->id => '5000.00']);
            }

            // 4. The month-1 management fee (agreement-driven, snapshot).
            $feePeriod = $firstMonth !== null ? $firstMonth->period_month->format('Y-m') : $lease->start_date->format('Y-m');
            $fee = $fees->calculate($lease, $feePeriod, $specialist);

            // 5. The month-1 payout: calculated → approved (not paid yet).
            // The approval gate is a workspace-scoped permission — point
            // Spatie's team at the workspace for the walk (seeding runs
            // outside the /w/{workspace} context).
            $payout = $payouts->calculate($lease, $feePeriod, $specialist);
            app(PermissionRegistrar::class)->setPermissionsTeamId($workspace->id);
            try {
                $payouts->approve($payout, $manager);
            } finally {
                app(PermissionRegistrar::class)->setPermissionsTeamId(null);
            }
        } catch (\Throwable $exception) {
            $this->command->warn("FinanceDemoSeeder: finance walk skipped: {$exception->getMessage()}");
        }
    }
}
