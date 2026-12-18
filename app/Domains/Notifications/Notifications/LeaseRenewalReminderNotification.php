<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use App\Domains\Leases\Models\Lease;
use App\Domains\Notifications\Channels\DeliveryLoggedMailChannel;
use App\Domains\Notifications\Notifications\Concerns\UsesEmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * BR-85 — the lease-renewal reminder: the lease's end date has entered
 * the configured reminder window (defaults 60/30 days). Sent ONCE per
 * lease — the `renewal_reminder_sent_at` stamp is the dedupe key, set by
 * LeaseLifecycle::flagRenewalReminder before the notification goes out.
 */
class LeaseRenewalReminderNotification extends Notification
{
    use Queueable;
    use UsesEmailTemplate;

    public function __construct(public Lease $lease) {}

    /**
     * @return array<int, string|class-string>
     */
    public function via(object $notifiable): array
    {
        return ['database', DeliveryLoggedMailChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->renderTemplate('lease-renewal-reminder', $notifiable, [
            'lease_reference' => $this->lease->lease_reference,
            'end_date' => $this->lease->end_date->toDateString(),
            'property_name' => $this->lease->property->name,
            'app_url' => config('app.url'),
        ]);
    }

    public function deliveryContext(): ?Lease
    {
        return $this->lease;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Lease renewal reminder',
            'message' => sprintf('%s ends on %s — time to discuss renewal.', $this->lease->lease_reference, $this->lease->end_date->toDateString()),
            'icon' => 'pi-calendar-clock',
        ];
    }
}
