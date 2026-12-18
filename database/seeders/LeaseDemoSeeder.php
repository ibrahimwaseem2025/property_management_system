<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Acquisition\Enums\ApplicationStatus;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Leases\Services\SignatureService;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * LeaseDemoSeeder — the Phase R6 slice of the integrated development
 * dataset (IMPLEMENTATION-ROADMAP §R6/§5): the Malé application advances
 * through the REAL lease walk — approved lease → manager approval →
 * document v1 → dual signatures → ACTIVE — and the unit's offer ends
 * `rented`. Prerequisites: the foundation stack through
 * AcquisitionDemoSeeder (the under-review application rides R4's slice).
 */
class LeaseDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping LeaseDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        $lifecycle = app(LeaseLifecycle::class);

        $specialist = User::query()->where('email', 'specialist@example.test')->first();
        $manager = User::query()->where('email', 'manager@example.test')->first();

        if ($specialist === null || $manager === null) {
            $this->command->warn('Staff users missing; skipping LeaseDemoSeeder. Run ProfileDemoSeeder first.');

            return;
        }

        $application = RentalApplication::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', ApplicationStatus::UnderReview->value)
            ->orderBy('id')
            ->first();

        if ($application === null) {
            $this->command->warn('No under-review application; skipping LeaseDemoSeeder. Run AcquisitionDemoSeeder first.');

            return;
        }

        if (Lease::query()->where('workspace_id', $workspace->id)->exists()) {
            return; // already seeded (idempotent)
        }

        try {
            // 1. The review decision: approve the application (reservation).
            app(ApplicationLifecycle::class)->approve($application, $specialist, 'Employment and reference checks passed.');

            // 2. The lease draft (BR-50 gates re-checked inside).
            $lease = $lifecycle->draftFromApplication($application->refresh(), $specialist, [
                'startDate' => $application->requested_start_date->toDateString(),
                'durationMonths' => $application->requested_duration_months,
                'monthlyRent' => $application->listing->monthly_rent,
                'advanceAmount' => $application->listing->monthly_rent,
                'securityDepositAmount' => $application->listing->monthly_rent,
                'paymentFrequency' => 'monthly',
            ]);

            // 3. The manager approval (BR-52, four-eyes) + the freeze.
            $lifecycle->approve($lease, $manager);
            $lifecycle->sendForSignatures($lease->refresh(), $specialist);

            // 4. The dual signatures on the final version (owner + client).
            $service = app(SignatureService::class);
            $document = $lease->documents()->orderByDesc('document_version')->first();

            $ownerSignature = $document->signatures()->role('owner')->sole();
            $clientSignature = $document->signatures()->role('client')->sole();

            $service->sign($ownerSignature, $ownerSignature->signer, [
                'method' => 'typed_name',
                'typedName' => $ownerSignature->signer->fullName(),
                'ipAddress' => '10.20.0.8',
                'userAgent' => 'H4R Portal',
                'consentTextVersion' => '2026-06',
            ]);
            $service->sign($clientSignature, $clientSignature->signer, [
                'method' => 'typed_name',
                'typedName' => $clientSignature->signer->fullName(),
                'ipAddress' => '10.20.0.19',
                'userAgent' => 'H4R Portal',
                'consentTextVersion' => '2026-06',
            ]);

            // 5. The activation transaction (BR-57): listing rented,
            //    application converted, history recorded.
            $lifecycle->activate($lease->refresh(), $specialist);
        } catch (\Throwable $exception) {
            $this->command->warn("LeaseDemoSeeder: lease walk skipped: {$exception->getMessage()}");
        }
    }
}
