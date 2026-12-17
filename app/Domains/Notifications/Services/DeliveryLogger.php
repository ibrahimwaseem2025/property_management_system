<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Domains\Notifications\Contracts\SmsGateway;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * DeliveryLogger — the single writer of notification_delivery_logs. It
 * WRAPS the outbound mail (and, once a provider is chosen, SMS) sending:
 * the transport attempt runs inside try/catch and the outcome — channel,
 * recipient, notification class, business context, attempts, failure
 * reason, sent-at — lands in the log.
 *
 * PRIVACY CONTRACT: the log stores ENVELOPE METADATA ONLY. No message
 * bodies, no rendered HTML, no template variables. The failure reason is
 * the transport's own exception message (connection refused, timeout) —
 * never user content.
 *
 * Append-only: each attempt writes its own row (a retry is a NEW row).
 */
class DeliveryLogger
{
    /**
     * Send a mailable/MailMessage through the mail transport and record
     * the attempt.
     *
     * @param  object  $notifiable  the recipient (the kit's User)
     * @param  Mailable|MailMessage  $mailable
     * @param  string|null  $notificationClass  the notification class behind the send
     * @param  Model|null  $context  the business record that triggered the send
     */
    public function sendMail(object $notifiable, object $mailable, ?string $notificationClass = null, ?Model $context = null): bool
    {
        try {
            if ($mailable instanceof Mailable) {
                Mail::to($notifiable)->send($mailable);
            } else {
                // A MailMessage (the UsesEmailTemplate shape) cannot ride
                // PendingMail::send — the framework's own MailChannel sends
                // it through the raw mailer. Render it and send as a raw
                // HTML body; Mail::fake() intercepts this path too.
                $email = $notifiable instanceof User
                    ? $notifiable->email
                    : ($notifiable->routeNotificationFor('mail') ?? null);

                if ($email === null || $email === '' || ! is_string($email)) {
                    throw new RuntimeException('The recipient has no mail address to deliver to.');
                }

                Mail::mailer()->raw(
                    (string) $mailable->render(),
                    function (Message $message) use ($email, $mailable): void {
                        $message->to($email)->subject((string) $mailable->subject);
                    },
                );
            }
        } catch (Throwable $exception) {
            $this->record(
                $notifiable,
                $context,
                'mail',
                $notificationClass,
                'failed',
                $exception->getMessage(),
            );

            return false;
        }

        $this->record($notifiable, $context, 'mail', $notificationClass, 'sent', null);

        return true;
    }

    /**
     * Send an SMS through the configured provider. With no provider
     * configured (the planning UD-11 left the provider unselected), the
     * channel is simply not attempted — nothing sent, nothing logged; the
     * future provider plugs in through config('services.sms') and its
     * attempts ride the same log.
     */
    public function sendSms(object $notifiable, string $phone, string $message): bool
    {
        if (! config('services.sms.enabled', false)) {
            return false;
        }

        try {
            // The gateway contract ships with the provider decision (planning
            // UD-11). Until then a configured-but-unbound gateway is a loud
            // configuration error, not a silent drop.
            $gateway = app()->bound(SmsGateway::class)
                ? app(SmsGateway::class)
                : throw new RuntimeException('No SMS gateway is bound (provider decision UD-11 pending).');

            $gateway->send($phone, $message);
        } catch (Throwable $exception) {
            $this->record(
                $notifiable,
                null,
                'sms',
                null,
                'failed',
                $exception->getMessage(),
            );

            return false;
        }

        $this->record($notifiable, null, 'sms', null, 'sent', null);

        return true;
    }

    /**
     * Write one append-only telemetry row. Never called with message
     * content — callers pass envelope metadata only.
     */
    private function record(object $notifiable, ?Model $context, string $channel, ?string $notificationClass, string $status, ?string $failureReason): void
    {
        try {
            DB::table('notification_delivery_logs')->insert([
                'workspace_id' => $this->resolveWorkspaceId($context, $notifiable),
                'recipient_user_id' => $notifiable instanceof User ? $notifiable->id : null,
                'channel' => $channel,
                'notification_class' => $notificationClass !== null && mb_strlen($notificationClass) > 150
                    ? mb_substr($notificationClass, 0, 150)
                    : $notificationClass,
                'context_type' => $context?->getMorphClass(),
                'context_id' => $context?->getKey(),
                'status' => $status,
                'attempts' => 1,
                'failure_reason' => $failureReason !== null ? mb_substr($failureReason, 0, 2000) : null,
                'sent_at' => $status === 'sent' ? now() : null,
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            // Telemetry must never break the send path — but it must also
            // never fail silently.
            Log::warning('Failed to write a notification delivery log: '.$exception->getMessage());
        }
    }

    private function resolveWorkspaceId(?Model $context, object $notifiable): ?int
    {
        if ($context !== null && isset($context->workspace_id)) {
            return (int) $context->workspace_id;
        }

        if ($notifiable instanceof User) {
            // A portal recipient's delivery is anchored to one of their
            // workspaces (the demo workspace contract); staff deliveries
            // without a context stay platform-level (NULL).
            return null;
        }

        return null;
    }
}
