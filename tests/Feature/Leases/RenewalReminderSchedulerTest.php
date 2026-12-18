<?php

use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Notifications\Notifications\LeaseRenewalReminderNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * BR-85 / UC-19 — the renewal-reminder scheduler: the daily sweep flags
 * ACTIVE leases whose end date falls inside the configured reminder
 * windows (AppSetting renewal_reminder_days_first/_second, defaults 60/30)
 * and notifies the client + owner. The R6 `renewal_reminder_sent_at`
 * stamp is the dedupe key — a lease is reminded ONCE, ever.
 */
function aLeaseEndingIn(int $days, LeaseStatus $status = LeaseStatus::Active): array
{
    $ctx = financeActiveLease();
    $lease = $ctx['lease'];
    $lease->forceFill([
        'end_date' => now()->startOfDay()->addDays($days),
        'status' => $status,
    ])->saveQuietly();

    return [$ctx, $lease->refresh()];
}

it('flags and notifies for an active lease inside the first reminder window', function () {
    Notification::fake();
    [$ctx, $lease] = aLeaseEndingIn(45);

    $this->artisan('leases:send-renewal-reminders')->assertSuccessful();

    $lease->refresh();
    expect($lease->renewal_reminder_sent_at)->not->toBeNull();

    Notification::assertSentTo($ctx['client']->user, LeaseRenewalReminderNotification::class);
    Notification::assertSentTo($lease->ownerProfile->user, LeaseRenewalReminderNotification::class);
});

it('dedupes: the second sweep never re-sends the reminder (BR-85)', function () {
    Notification::fake();
    [$ctx, $lease] = aLeaseEndingIn(45);

    $this->artisan('leases:send-renewal-reminders')->assertSuccessful();
    $stamp = $lease->refresh()->renewal_reminder_sent_at;
    expect($stamp)->not->toBeNull();

    Notification::fake();

    $this->artisan('leases:send-renewal-reminders')->assertSuccessful();

    Notification::assertNothingSent();
    expect($lease->refresh()->renewal_reminder_sent_at->equalTo($stamp))->toBeTrue();
});

it('skips leases outside every reminder window', function () {
    Notification::fake();
    [$ctx, $lease] = aLeaseEndingIn(200);

    $this->artisan('leases:send-renewal-reminders')->assertSuccessful();

    Notification::assertNothingSent();
    expect($lease->refresh()->renewal_reminder_sent_at)->toBeNull();
});

it('skips non-active leases', function () {
    Notification::fake();
    [$ctx, $lease] = aLeaseEndingIn(45, LeaseStatus::Expired);

    $this->artisan('leases:send-renewal-reminders')->assertSuccessful();

    Notification::assertNothingSent();
    expect($lease->refresh()->renewal_reminder_sent_at)->toBeNull();
});

it('respects --dry-run: flags nothing, sends nothing', function () {
    Notification::fake();
    [$ctx, $lease] = aLeaseEndingIn(45);

    $this->artisan('leases:send-renewal-reminders', ['--dry-run' => true])->assertSuccessful();

    Notification::assertNothingSent();
    expect($lease->refresh()->renewal_reminder_sent_at)->toBeNull();
});

it('sends through the delivery-logged mail channel so the attempt is recorded', function () {
    // No notification fake here: the REAL pipeline runs (database channel
    // + the delivery-logged mail channel) with only the mail transport
    // intercepted by Mail::fake().
    Mail::fake();
    [$ctx, $lease] = aLeaseEndingIn(45);

    $this->artisan('leases:send-renewal-reminders')->assertSuccessful();

    $row = DB::table('notification_delivery_logs')
        ->where('notification_class', LeaseRenewalReminderNotification::class)
        ->first();
    expect($row)->not->toBeNull()
        ->and($row->channel)->toBe('mail')
        ->and($row->status)->toBe('sent')
        ->and((int) $row->context_id)->toBe($lease->id)
        ->and($row->context_type)->toBe('lease');
});
