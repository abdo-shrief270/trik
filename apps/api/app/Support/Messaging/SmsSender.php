<?php

declare(strict_types=1);

namespace App\Support\Messaging;

/**
 * Sends a text message by SMS (#198: the fallback for a number that is not on WhatsApp). Trik has no SMS provider yet:
 * the bound implementation is `FakeSmsSender`, which sends nothing. A real provider implements this and is bound in
 * its place (config `messaging.sms_provider`).
 */
interface SmsSender
{
    /**
     * @return string the provider's id for the message
     *
     * @throws SmsNotTaken when the provider surely didn't take it. Anything else that is thrown (no answer, a gateway's error page) counts
     *                     as "it may arrive", and nobody sends it again.
     */
    public function send(string $phoneDigits, string $text): string;

    public function name(): string;

    /** Do messages reach anyone here? Without it nobody is told a message was sent, and nothing waits for one. */
    public function usable(): bool;
}
