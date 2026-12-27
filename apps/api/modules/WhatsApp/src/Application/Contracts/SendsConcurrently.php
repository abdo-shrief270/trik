<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Contracts;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Sending\OpenCalls;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\SendResult;

/** A provider that can have many messages on their way at once: Meta and 360dialog. One without it sends them one by one (send()). */
interface SendsConcurrently
{
    /**
     * As send(), but returns at once. The answer comes while $handler is driven (OpenCalls::tick()).
     *
     * @param  string  $rowId  Trik's id of the message, as send() has it: without it a receipt can't find a message whose answer never came
     * @param  callable  $handler  the Guzzle handler that keeps the calls and the connections
     * @param  Closure(): bool  $leaves  asked right before the request goes out, each time it would: false stops it
     * @return PromiseInterface a SendResult, or rejected with ProviderRequestFailed
     *
     * @see OpenCalls
     * @see ProviderRequestFailed
     * @see SendResult
     */
    public function sendLater(PhoneNumber $to, OutgoingMessage $message, string $rowId, callable $handler, Closure $leaves): PromiseInterface;
}
