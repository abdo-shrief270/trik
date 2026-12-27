<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Queue\TurnLapsing;
use Modules\Channels\Infrastructure\Models\ChannelMessage;

/**
 * A Messenger or Instagram reply that kept the next one to the same person waiting for too long (SendChannelMessage::HOLD_SECONDS): it is marked
 * failed before the later one goes, so the person never reads them in the wrong order. As WhatsApp's FailOvertakenMessage.
 */
final class FailOvertakenReply
{
    public function handle(TurnLapsing $event): void
    {
        if (! str_starts_with($event->lane, 'channel-send:')) {
            return;
        }
        // one statement: what its job just sent stays sent. One that was at Meta when its worker died may have arrived
        ChannelMessage::query()->whereKey($event->place)->where('status', 'queued')->whereRaw("coalesce(error->>'code', '') <> 'sending'")->update(['status' => 'failed',
            'error' => json_encode(['code' => 'send-overtaken', 'message' => 'It could not be sent for some minutes, and a later message to this person was waiting. Send it again if it still matters.'], JSON_THROW_ON_ERROR)]);
        ChannelMessage::query()->whereKey($event->place)->where('status', 'queued')->update(['status' => 'failed',
            'error' => json_encode(['code' => 'send-outcome-unknown', 'message' => 'The send was interrupted; it may or may not have reached the customer.'], JSON_THROW_ON_ERROR)]);
    }
}
