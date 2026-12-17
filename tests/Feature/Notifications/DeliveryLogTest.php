<?php

use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Notifications\Notifications\MaintenanceSubmittedNotification;
use App\Domains\Notifications\Services\DeliveryLogger;
use Illuminate\Mail\Mailer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * The delivery log (assignment R8): every outbound mail attempt is
 * recorded — channel, recipient, notification class, outcome, attempts,
 * failure reason — with NO message bodies and no sensitive content, ever.
 */
beforeEach(function () {
    $this->ctx = maintenanceContext();
    $this->workspace = $this->ctx['workspace'];
    $this->recipient = $this->ctx['client']->user;
    $this->logger = app(DeliveryLogger::class);
});

function deliveryLogRows(): Collection
{
    return DB::table('notification_delivery_logs')->orderBy('id')->get();
}

function aMaintenanceContext(): MaintenanceRequest
{
    $test = test();

    return MaintenanceRequest::factory()->createOne([
        'workspace_id' => $test->ctx['workspace']->id,
        'property_id' => $test->ctx['property']->id,
        'reported_by_user_id' => $test->recipient->id,
    ]);
}

it('records a successful mail attempt with context and class, but no body', function () {
    $context = aMaintenanceContext();

    $sent = $this->logger->sendMail(
        $this->recipient,
        (new MailMessage)->subject('Test subject')->line('A line of body copy'),
        'App\\Fake\\NotificationClass',
        $context,
    );

    expect($sent)->toBeTrue();

    $rows = deliveryLogRows();
    expect($rows)->toHaveCount(1);

    $row = $rows->first();
    expect($row->channel)->toBe('mail')
        ->and($row->status)->toBe('sent')
        ->and((int) $row->attempts)->toBe(1)
        ->and($row->recipient_user_id)->toBe($this->recipient->id)
        ->and($row->notification_class)->toBe('App\\Fake\\NotificationClass')
        ->and($row->context_type)->toBe('maintenance_request')
        ->and((int) $row->context_id)->toBe($context->id)
        ->and($row->sent_at)->not->toBeNull()
        ->and($row->failure_reason)->toBeNull();

    // NO sensitive content: neither the subject nor any body fragment is
    // stored anywhere on the row.
    foreach ((array) $row as $value) {
        expect((string) $value)->not->toContain('Test subject')
            ->and((string) $value)->not->toContain('body copy');
    }
});

it('records the failure and its reason when the transport throws', function () {
    $mailer = Mockery::mock(Mailer::class)->makePartial();
    $mailer->shouldReceive('raw')->andThrow(new RuntimeException('SMTP connection refused'));
    Mail::shouldReceive('mailer')->andReturn($mailer);

    $sent = $this->logger->sendMail(
        $this->recipient,
        (new MailMessage)->subject('Will fail'),
        'App\\Fake\\NotificationClass',
        null,
    );

    expect($sent)->toBeFalse();

    $row = deliveryLogRows()->first();
    expect($row->status)->toBe('failed')
        ->and($row->failure_reason)->toContain('SMTP connection refused')
        ->and($row->sent_at)->toBeNull();
});

it('records every attempt as its own append-only row', function () {
    $this->logger->sendMail(
        $this->recipient,
        (new MailMessage)->subject('First attempt'),
        'App\\Fake\\NotificationClass',
        null,
    );

    // A second, failed attempt for the same recipient + notification
    // records a NEW row with its own outcome (append-only telemetry).
    Mail::shouldReceive('raw')->andThrow(new RuntimeException('timeout'));
    $this->logger->sendMail(
        $this->recipient,
        (new MailMessage)->subject('Second attempt'),
        'App\\Fake\\NotificationClass',
        null,
    );

    $rows = deliveryLogRows();
    expect($rows)->toHaveCount(2)
        ->and($rows->last()->status)->toBe('failed');
});

it('does not log an sms attempt when no provider is configured', function () {
    config()->set('services.sms.enabled', false);

    expect($this->logger->sendSms($this->recipient, '+9607780000', 'A text'))->toBeFalse()
        ->and(deliveryLogRows())->toBeEmpty();
});

it('flows through the notification pipeline: database row + delivery-logged mail', function () {
    Mail::fake();

    $context = aMaintenanceContext();

    Notification::sendNow(
        [$this->recipient],
        new MaintenanceSubmittedNotification($context),
    );

    // The database channel wrote the in-app row…
    expect($this->recipient->notifications()->where('type', MaintenanceSubmittedNotification::class)->exists())->toBeTrue();

    // …and the delivery-logged mail channel recorded the attempt.
    $row = deliveryLogRows()->first();
    expect($row->channel)->toBe('mail')
        ->and($row->status)->toBe('sent')
        ->and($row->notification_class)->toBe(MaintenanceSubmittedNotification::class);
});
