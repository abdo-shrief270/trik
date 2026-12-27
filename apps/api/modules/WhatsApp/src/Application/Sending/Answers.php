<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Sending;

use Modules\WhatsApp\Application\CampaignHold;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\SendResult;

/**
 * What a campaign does with WhatsApp's answer to one message (packages/contracts/fixtures/whatsapp-send-answers.json, as
 * services/internal/dispatch): the send's outcome (read), and what the answer says about the number (tell): a throttle pauses it for everybody,
 * failures in a row hold its campaigns. The first asks nobody, so an answer isn't lost with Redis, where the second is written. Stateless (Octane).
 *
 * @phpstan-import-type Outcome from BroadcastSends
 */
final class Answers
{
    /** @return Outcome */
    public static function read(OpenCall $call): array
    {
        $send = $call->send;
        $answer = $call->answer;

        if ($answer instanceof SendResult) {
            return ['send' => $send, 'result' => 'sent', 'message_id' => $answer->messageId];
        }
        if ($answer === null || $answer->mayHaveArrived) {
            // no clear answer: the customer may have it, so it is never sent again
            return ['send' => $send, 'result' => 'failed', 'error' => DrainBroadcast::IN_DOUBT];
        }
        if (! $answer->retryable) {
            return ['send' => $send, 'result' => 'failed', 'error' => $answer->toArray()];
        }
        $throttled = $answer->throttled();
        // throttled: the whole number pauses (Retry-After when the provider says); a 5xx, or never connected: this send backs off
        $wait = $throttled ? SendRate::pauseAfter($answer, $send->attempts) : min(60, 2 ** $send->attempts);
        // a limit of the number's says nothing about this message, and all that were on their way meet it together: none is given up for it
        $last = $send->attempts >= DrainBroadcast::MAX_SEND_ATTEMPTS && (! $throttled || $answer->providerCode === '131056');

        return ['send' => $send, 'result' => $last ? 'failed' : 'retry', 'error' => $answer->toArray(), 'wait' => $wait];
    }

    /**
     * For everybody who sends from the number, once for each answer.
     *
     * @param  list<OpenCall>  $calls
     */
    public static function tell(array $calls): void
    {
        foreach ($calls as $call) {
            $number = $call->campaign->numberId;
            $answer = $call->answer;
            match (true) {
                $answer instanceof SendResult => CampaignHold::answered($number),
                $answer === null || $answer->mayHaveArrived => CampaignHold::failed($number),
                $answer->throttled() => SendRate::throttled($number, $answer, $call->send->attempts),
                $answer->retryable && ($answer->httpStatus === null || $answer->httpStatus >= 500) => CampaignHold::failed($number),
                default => CampaignHold::answered($number),
            };
        }
    }
}
