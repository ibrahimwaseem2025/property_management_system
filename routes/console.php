<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Backups (spatie/laravel-backup)
Schedule::command('backup:clean')->daily()->at('01:30');
Schedule::command('backup:run')->daily()->at('02:00');
Schedule::command('backup:monitor')->daily()->at('06:00');

// Activity log cleanup. (Pulse trims its own data automatically during ingest
// per config('pulse.storage.trim.keep') — there is no `pulse:trim` command.)
Schedule::command('activitylog:clean')->daily();

// Notification digests
Schedule::command('notifications:digest --frequency=daily')->dailyAt('08:00');
Schedule::command('notifications:digest --frequency=weekly')->weeklyOn(1, '08:00');

// Per-user storage usage snapshot (feeds admin growth-over-time chart and
// refreshes the denormalized users.storage_used_bytes column as a backstop).
Schedule::command('app:snapshot-storage-usage')->dailyAt('03:15');

// Permanently delete file items that have been in the trash for 30+ days.
Schedule::command('app:purge-trashed-file-items')->dailyAt('03:45');

// Phase R7 — the finance scheduler: the rolling schedule top-up (daily,
// idempotent — settled/voided periods are never regenerated) and the
// month-end payout calculation walk (lands `calculated`, waits for the
// Branch Manager's approval).
Schedule::command('finance:generate-schedules')->dailyAt('02:10');
Schedule::command('finance:calculate-payouts')->monthlyOn(1, '05:00');

// Phase R8 — the BR-85 renewal reminder sweep: active leases inside the
// configured windows (defaults 60/30 days before end) are flagged once
// (the renewal_reminder_sent_at dedupe stamp) and the client + owner are
// notified through the delivery-logged channels.
Schedule::command('leases:send-renewal-reminders')->dailyAt('07:30');
