<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Sending;

use GuzzleHttp\Promise\PromiseInterface;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\SendResult;
use Throwable;

/**
 * One campaign message on its way to WhatsApp, and then its answer.
 *
 * @phpstan-import-type Send from BroadcastSends
 */
final class OpenCall
{
    /** Its request went out: from here on the customer may have the message. */
    public private(set) bool $left = false;

    public private(set) SendResult|ProviderRequestFailed|null $answer = null;

    /** Seconds the answer took. */
    public private(set) float $took = 0.0;

    public ?PromiseInterface $promise = null;

    public private(set) float $started;

    /** @param Send $send */
    public function __construct(public readonly CampaignRef $campaign, public readonly object $send)
    {
        $this->started = hrtime(true) / 1e9;
    }

    /**
     * The last thing before the request goes out. Only once: when a kept connection closes without an answer, curl sends the same
     * request again on a new one by itself, and the customer would get the message twice.
     */
    public function leaves(): bool
    {
        if ($this->left) {
            return false;
        }

        return $this->left = true;
    }

    public function ends(SendResult|Throwable $answer): void
    {
        if ($this->answer !== null) {
            return; // given up before
        }
        if ($answer instanceof Throwable && ! $answer instanceof ProviderRequestFailed) {
            report($answer); // a fault of ours: whether the customer has it depends on whether it went out
            $answer = new ProviderRequestFailed('The message could not be sent.', retryable: true, previous: $answer, mayHaveArrived: $this->left);
        }
        $this->answer = $answer;
        $this->took = hrtime(true) / 1e9 - $this->started;
        $this->promise = null;
    }

    /** No answer in time: it isn't waited for any more. */
    public function giveUp(): void
    {
        $promise = $this->promise;
        $this->ends(new ProviderRequestFailed('No answer in time.', retryable: true, mayHaveArrived: $this->left));
        $promise?->cancel();
    }
}
