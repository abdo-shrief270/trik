<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Events\EventPublisher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Facades\Cache;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Throwable;

/**
 * Sends one queued message. Retries throttling and outages with backoff; gives up on permanent errors. Not final: a
 * message carrying a secret goes through SendOutgoingSecretMessage (the same, encrypted on the queue).
 */
class SendOutgoingMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 6;

    public function __construct(
        public readonly string $messageId,
        public readonly PhoneNumber $to,
        public readonly OutgoingMessage $message,
        public readonly ?string $replyTo = null,
    ) {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    /** @return list<int> seconds between attempts */
    public function backoff(): array
    {
        return [10, 30, 120, 600, 1800];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // credentials no key can read (#362) don't get better with retries: fail now, once
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(ProviderRegistry $providers, EventPublisher $events): void
    {
        // Two copies of this job must never send at the same time (redelivery after a timeout).
        $lock = Cache::lock('whatsapp-send:'.$this->messageId, 120);

        if (! $lock->get()) {
            $this->release(30);

            return;
        }

        try {
            $this->send($providers, $events);
        } finally {
            $lock->release();
        }
    }

    private function send(ProviderRegistry $providers, EventPublisher $events): void
    {
        $row = Message::query()->find($this->messageId);

        if ($row === null || $row->status !== MessageStatus::Queued) {
            return; // already sent or cancelled: never send twice
        }

        $number = WhatsAppNumber::query()->findOrFail($row->number_id);
        // the number is paused after a throttle (#330, SendRate): wait it out without spending an attempt at the provider
        if (($cooling = SendRate::coolingFor($number->id)) > 0 && $this->attempts() < $this->tries) {
            $this->release($cooling);

            return;
        }
        $row->increment('attempts');

        try {
            $result = $providers->for($number->toConnected())->send($this->to, $this->message, $this->replyTo);
        } catch (ProviderRequestFailed $e) {
            $row->forceFill(['error' => $e->toArray()])->save();

            if (! $e->retryable) {
                $this->markFailed($row, $events);
                $this->fail($e);

                return;
            }
            // throttled: pause the number for the provider's Retry-After and try this one again then
            if ($e->throttled() && $this->attempts() < $this->tries) {
                $this->release(SendRate::throttled($number->id, $e, $this->attempts()));

                return;
            }

            throw $e;
        }

        $row->forceFill([
            'provider_message_id' => $result->messageId,
            'status' => MessageStatus::Sent,
            'sent_at' => now(),
            'error' => null,
        ])->save();

        $events->publish(new MessageStatusChanged($row->workspace_id, $row->number_id, $row->id, $result->messageId, MessageStatus::Sent));
    }

    /** Called by the queue after the last attempt. */
    public function failed(?Throwable $e): void
    {
        $row = Message::query()->find($this->messageId);

        if ($row !== null && $row->status === MessageStatus::Queued) {
            if ($e instanceof UnreadableSecret) {
                $row->forceFill(['error' => ['message' => 'The number\'s credentials can no longer be read: connect it again.', 'retryable' => false, 'http_status' => null, 'code' => 'credentials-unreadable']])->save();
            }
            $this->markFailed($row, app(EventPublisher::class));
        }
    }

    private function markFailed(Message $row, EventPublisher $events): void
    {
        $row->forceFill(['status' => MessageStatus::Failed, 'failed_at' => now()])->save();
        $events->publish(new MessageStatusChanged($row->workspace_id, $row->number_id, $row->id, (string) $row->provider_message_id, MessageStatus::Failed));
    }
}
