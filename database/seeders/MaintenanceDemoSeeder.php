<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Leases\Models\Lease;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Seeder;

/**
 * MaintenanceDemoSeeder — the Phase R8 slice of the integrated
 * development dataset (IMPLEMENTATION-ROADMAP §R8/§5): the ACTIVE Malé
 * lease's client reports a plumbing issue that walks the REAL ST-07
 * pipeline — submitted → triaged → assigned → in_progress (one public +
 * one internal update) → resolved — with one specialist-recorded,
 * manager-approved cost. Prerequisites: LeaseDemoSeeder (the active lease
 * is the reporter's lease context) and ProfileDemoSeeder (the staff).
 */
class MaintenanceDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = Workspace::query()
            ->where('slug', config('workspaces.default_workspace_slug', 'default'))
            ->first();

        if ($workspace === null) {
            $this->command->warn('Default workspace not found; skipping MaintenanceDemoSeeder. Run WorkspaceSeeder first.');

            return;
        }

        if (MaintenanceRequest::query()->where('workspace_id', $workspace->id)->exists()) {
            return; // already seeded (idempotent)
        }

        $specialist = User::query()->where('email', 'specialist@example.test')->first();
        $manager = User::query()->where('email', 'manager@example.test')->first();

        if ($specialist === null || $manager === null) {
            $this->command->warn('Staff users missing; skipping MaintenanceDemoSeeder. Run ProfileDemoSeeder first.');

            return;
        }

        $lease = Lease::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();

        if ($lease === null) {
            $this->command->warn('No active lease; skipping MaintenanceDemoSeeder. Run LeaseDemoSeeder first.');

            return;
        }

        $reporter = User::query()->find($lease->clientProfile->user_id);

        if ($reporter === null) {
            $this->command->warn('The active lease has no client user; skipping MaintenanceDemoSeeder.');

            return;
        }

        $lifecycle = app(MaintenanceLifecycle::class);

        try {
            // 1. The client report (BR-80: active lease on the property).
            $request = $lifecycle->submit($lease->property, $reporter, [
                'category' => 'plumbing',
                'priority' => 'high',
                'title' => 'Kitchen sink leaking under the cabinet',
                'description' => 'Water pools under the sink every time the tap runs; the cabinet floor is starting to swell.',
            ]);

            // 2. The specialist triages and takes the assignment.
            $lifecycle->triage($request->refresh(), $specialist, 'Confirmed with the tenant by phone; plumber booked for tomorrow morning.');
            $lifecycle->assign($request->refresh(), $specialist, $specialist);

            // 3. Work progresses: one PUBLIC and one INTERNAL update (BR-82).
            $lifecycle->progress($request->refresh(), $specialist, 'Plumber visited and replaced the mixer valve; monitoring for a day.', 'public');
            $lifecycle->progress($request->refresh(), $specialist, 'Cabinet base needs repainting — cost estimate MVR 850, owner asked to approve before we proceed.', 'internal');

            // 4. Resolved with mandatory notes.
            $lifecycle->resolve($request->refresh(), $specialist, 'Valve replaced and leak verified dry after 24h. Cabinet repainted on request.');

            // 5. The cost: recorded by the specialist, approved by the
            //    manager (the four-eyes — no self-approval).
            $cost = $lifecycle->recordCost($request->refresh(), $specialist, [
                'amount' => '850.00',
                'description' => 'Mixer valve replacement + cabinet repaint',
                'vendor' => 'Male Plumbing Services',
                'reference' => 'INV-2026-0042',
            ]);
            $lifecycle->approveCost($cost, $manager);
        } catch (\Throwable $exception) {
            $this->command->warn("MaintenanceDemoSeeder: maintenance walk skipped: {$exception->getMessage()}");
        }
    }
}
