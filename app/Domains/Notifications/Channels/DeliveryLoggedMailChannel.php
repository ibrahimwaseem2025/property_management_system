<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Channels;

use App\Domains\Notifications\Services\DeliveryLogger;
use Illuminate\Notifications\Notification;

/**
 * The delivery-logged mail channel: the notifications' `via()` array
 * includes this class INSTEAD of the plain `mail` channel when the send
 * must be recorded (BR-85 / UC-19 postcondition: "delivery recorded").
 * It delegates the actual transport to Notifications\DeliveryLogger,
 * which wraps mail/sms sending and writes notification_delivery_logs —
 * envelope metadata only, never bodies.
 */
class DeliveryLoggedMailChannel
{
    public function __construct(private readonly DeliveryLogger $logger) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toMail')) {
            return;
        }

        $mailable = $notification->toMail($notifiable);

        $context = method_exists($notification, 'deliveryContext')
            ? $notification->deliveryContext()
            : null;

        $this->logger->sendMail(
            $notifiable,
            $mailable,
            $notification::class,
            $context,
        );
    }
}
