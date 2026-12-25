<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Events\EventPublisher;
use App\Support\Queue\TurnLapsing;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Infrastructure\Models\Message;

/**
 * A message that could not be sent for SendOutgoingMessage::HOLD_SECONDS while a later one to the same customer waits:
 * it is marked failed (`send-overtaken`) before the later one goes. Its job finds that and sends nothing, so a customer
 * never gets an earlier message after a later one; the seller sees it failed and can send it again.
 */
final class FailOvertakenMessage
{
    public const string CODE = 'send-overtaken';

    public function __construct(private readonly EventPublisher $events) {}

    public function handle(TurnLapsing $event): void
    {
        if (! str_starts_with($event->lane, 'send:')) {
            return;
        }
        $row = Message::query()->find($event->place);
        // one statement: a message its job just sent stays sent
        $failed = $row === null ? 0 : Message::query()->whereKey($row->id)->where('status', MessageStatus::Queued->value)->update([
            'status' => MessageStatus::Failed->value,
            'failed_at' => now(),
            'error' => json_encode(['message' => 'It could not be sent for some minutes, and a later message to the customer was waiting. Send it again if it still matters.',
                'retryable' => false, 'http_status' => null, 'code' => self::CODE], JSON_THROW_ON_ERROR),
        ]);
        if ($row !== null && $failed > 0) {
            $this->events->publish(new MessageStatusChanged($row->workspace_id, $row->number_id, $row->id, (string) $row->provider_message_id, MessageStatus::Failed));
        }
    }
}
