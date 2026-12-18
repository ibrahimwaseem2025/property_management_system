<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Contracts;

/**
 * The SMS gateway contract — the provider decision (planning UD-11) is
 * still open, so no gateway ships with this phase. When one is chosen,
 * bind an implementation of this contract and switch on
 * config('services.sms.enabled'); DeliveryLogger's sms path (attempts,
 * failures, the no-body privacy contract) then runs unchanged.
 */
interface SmsGateway
{
    /**
     * Send a text message. Implementations throw on transport failure —
     * DeliveryLogger records the attempt and its failure reason.
     */
    public function send(string $phone, string $message): void;
}
