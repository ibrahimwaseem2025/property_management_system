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
 * BR-85 — a rent payment was recorded: the client gets their receipt
 * confirmation, the owner hears that money came in for their property.
 * The owner copy names the PROPERTY, never the tenant (the AR-13
 * anonymisation discipline extends to the notification surface).
 */
class PaymentRecordedNotification extends Notification
{
    use Queueable;
    use UsesEmailTemplate;

    public function __construct(
        public Lease $lease,
        public string $receiptNumber,
        public string $amount,
        public string $paidOn,
    ) {}

    /**
     * @return array<int, string|class-string>
     */
    public function via(object $notifiable): array
    {
        return ['database', DeliveryLoggedMailChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->renderTemplate('payment-recorded', $notifiable, [
            'receipt_number' => $this->receiptNumber,
            'amount' => $this->amount,
            'paid_on' => $this->paidOn,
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
            'title' => 'Payment recorded',
            'message' => sprintf('Receipt %s — %s MVR on %s (%s).', $this->receiptNumber, $this->amount, $this->paidOn, $this->lease->property->name),
            'icon' => 'pi-money-bill',
        ];
    }
}
