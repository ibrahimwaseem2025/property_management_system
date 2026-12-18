<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Notifications;

use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Notifications\Channels\DeliveryLoggedMailChannel;
use App\Domains\Notifications\Notifications\Concerns\UsesEmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * BR-81/FR-38 — a maintenance request was submitted for a property: the
 * branch staff and the owners are told (the reporter is never told about
 * their own report). In-app through the database channel, email through
 * the delivery-logged channel so the attempt lands in the delivery log.
 */
class MaintenanceSubmittedNotification extends Notification
{
    use Queueable;
    use UsesEmailTemplate;

    public function __construct(public MaintenanceRequest $request) {}

    /**
     * @return array<int, string|class-string>
     */
    public function via(object $notifiable): array
    {
        return ['database', DeliveryLoggedMailChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->renderTemplate('maintenance-submitted', $notifiable, [
            'request_title' => $this->request->title,
            'property_name' => $this->request->property->name,
            'priority' => $this->request->priority->value,
            'category' => $this->request->category->value,
            'app_url' => config('app.url'),
        ]);
    }

    public function deliveryContext(): ?MaintenanceRequest
    {
        return $this->request;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Maintenance request submitted',
            'message' => sprintf('%s — %s (%s)', $this->request->property->name, $this->request->title, $this->request->priority->value),
            'icon' => 'pi-wrench',
        ];
    }
}
