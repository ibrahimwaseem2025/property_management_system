<?php

declare(strict_types=1);

namespace App\Domains\Leases\Console;

use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Leases\Services\LeaseLifecycle;
use App\Domains\Notifications\Notifications\LeaseRenewalReminderNotification;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * BR-85 / UC-19 — the daily renewal-reminder sweep. Active leases whose
 * end date has entered the configured reminder windows
 * (renewal_reminder_days_first/_second, defaults 60/30) are flagged
 * through LeaseLifecycle::flagRenewalReminder — the R6
 * `renewal_reminder_sent_at` stamp is the dedupe key, so a lease is
 * reminded ONCE — and the client + owner hear about it through the
 * delivery-logged notification channel.
 */
#[Signature('leases:send-renewal-reminders {--dry-run}')]
#[Description('Flag active leases inside the renewal reminder windows and notify client + owner (BR-85).')]
class SendRenewalReminders extends Command
{
    public function handle(LeaseLifecycle $lifecycle): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $settings = AppSetting::current();
        $widestWindow = max((int) $settings->renewal_reminder_days_first, (int) $settings->renewal_reminder_days_second);

        $candidates = Lease::query()
            ->withoutGlobalScope('workspace')
            ->where('status', LeaseStatus::Active->value)
            ->whereNull('renewal_reminder_sent_at')
            ->whereDate('end_date', '<=', now()->startOfDay()->addDays($widestWindow)->toDateString())
            ->get();

        $sent = 0;
        $skipped = 0;

        foreach ($candidates as $lease) {
            if ($dryRun) {
                $this->line("[dry-run] lease {$lease->lease_reference} ends {$lease->end_date->toDateString()}");

                continue;
            }

            // The flag IS the dedupe: it flips once, under the R6 window
            // arithmetic; only a successful flag sends the notification.
            if (! $lifecycle->flagRenewalReminder($lease->refresh(), now())) {
                $skipped++;

                continue;
            }

            $lease->refresh();

            $recipients = collect();

            $recipients->push($lease->clientProfile->user_id);
            $recipients->push($lease->ownerProfile->user_id);

            foreach ($recipients->unique()->all() as $userId) {
                $user = User::query()->find($userId);
                if ($user !== null) {
                    $user->notify(new LeaseRenewalReminderNotification($lease));
                }
            }

            $sent++;
        }

        $this->info("Flagged {$sent} lease(s) for renewal, skipped {$skipped}.");

        return self::SUCCESS;
    }
}
