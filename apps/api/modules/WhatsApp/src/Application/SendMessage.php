<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Http\Problem;
use App\Support\Queue\StoredJobs;
use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Modules\Media\Application\MediaLibrary;
use Modules\WhatsApp\Application\Events\LoggedMessage;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\Jobs\SendOutgoingSecretMessage;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\CloudApiPayload;

/**
 * Queues a message from a connected number. The message is logged as queued first,
 * then a job sends it with retries; status webhooks move it to delivered / read. The job is stored with the message (StoredJobs), so a
 * message that is in the log is always sent, or marked failed when it is too late for it (SendOutgoingMessage).
 */
final class SendMessage
{
    public function __construct(private readonly Dispatcher $events, private readonly StoredJobs $jobs) {}

    /**
     * @param  bool  $automatic  sent by Trik on its own (welcome and away messages): the inbox doesn't count it as an answer
     * @param  string|null  $apiKeyId  the developer API key that sent it (the public API): kept for the per-key cost split
     * @param  DateTimeInterface|null  $goodUntil  not worth sending after this (an away message, a code); two hours at most for every message
     */
    public function handle(WhatsAppNumber $number, PhoneNumber $to, OutgoingMessage $message, ?string $replyTo = null, ?string $sentBy = null, bool $automatic = false, ?string $apiKeyId = null, ?DateTimeInterface $goodUntil = null): Message
    {
        // every sender comes through here (API, inbox, confirmations, campaigns): a disconnected number sends nothing
        if ($number->status !== 'active') {
            throw Problem::conflict('number-disconnected', 'This WhatsApp number is disconnected. Connect it again in Settings → WhatsApp.');
        }

        // a blocked customer (#72) gets nothing automatic (confirmations, acknowledgements, courier updates): the message is
        // logged as failed, never sent, and the conversation isn't touched. A team member's own reply still goes out.
        if ($sentBy === null && app(BlockedNumbers::class)->isBlocked($to->digits)) {
            return Message::query()->create([
                'number_id' => $number->id,
                'direction' => Direction::Outbound,
                'contact_phone' => $to->digits,
                'type' => $message->type(),
                'body' => CloudApiPayload::message($to, $message, $replyTo),
                'status' => MessageStatus::Failed,
                'error' => ['message' => 'The customer is blocked: nothing automatic is sent to them.', 'retryable' => false, 'http_status' => null, 'code' => 'contact-blocked'],
                'failed_at' => now(),
                'api_key_id' => $apiKeyId,
            ]);
        }

        return DB::transaction(function () use ($number, $to, $message, $replyTo, $sentBy, $automatic, $apiKeyId, $goodUntil): Message {
            $fileId = $message instanceof MediaMessage ? $message->fileId : null;
            $row = Message::query()->create([
                'number_id' => $number->id,
                'direction' => Direction::Outbound,
                'contact_phone' => $to->digits,
                'type' => $message->type(),
                // a stored file (#65): its id rides along; the provider's media id is added when the send job uploads it
                'body' => [...CloudApiPayload::message($to, $message, $replyTo), ...($fileId !== null ? ['attachment_id' => $fileId] : [])],
                'status' => MessageStatus::Queued,
                'sent_by' => $sentBy,
                'automatic' => $automatic,
                'api_key_id' => $apiKeyId,
            ]);
            if ($fileId !== null) {
                app(MediaLibrary::class)->attach($fileId, $row->id);
            }

            $this->events->dispatch(new MessagesLogged($row->workspace_id, [new LoggedMessage(
                messageId: $row->id,
                numberId: $number->id,
                direction: Direction::Outbound,
                contactPhone: $to->digits,
                type: $message->type(),
                at: $row->created_at ?? now(),
                preview: OutgoingMessages::preview($message),
                sentBy: $sentBy,
                automatic: $automatic,
            )]));

            $this->jobs->dispatch((new SendOutgoingMessage($row->id, $to, $message, $replyTo, $number->id))->goodUntil($goodUntil));

            return $row;
        });
    }

    /**
     * A template carrying a secret (a one-time code, #287): the log, the inbox and the message's body keep `$logged` (the
     * same template with the secret masked), and the job that sends the real one is encrypted on the queue, so the code
     * is in no table, log or failed job in clear. Sent automatically; never to a blocked customer (409).
     */
    public function secret(string $numberId, PhoneNumber $to, TemplateMessage $message, TemplateMessage $logged, ?string $apiKeyId = null, ?DateTimeInterface $goodUntil = null): Message
    {
        $number = WhatsAppNumber::query()->findOrFail($numberId);
        if ($number->status !== 'active') {
            throw Problem::conflict('number-disconnected', 'This WhatsApp number is disconnected. Connect it again in Settings → WhatsApp.');
        }
        if (app(BlockedNumbers::class)->isBlocked($to->digits)) {
            throw Problem::conflict('contact-blocked', 'This customer is blocked: nothing automatic is sent to them.');
        }

        return DB::transaction(function () use ($number, $to, $message, $logged, $apiKeyId, $goodUntil): Message {
            $row = Message::query()->create([
                'number_id' => $number->id, 'direction' => Direction::Outbound, 'contact_phone' => $to->digits, 'type' => $logged->type(),
                'body' => CloudApiPayload::message($to, $logged), 'status' => MessageStatus::Queued, 'sent_by' => null, 'automatic' => true,
                'api_key_id' => $apiKeyId,
            ]);
            $this->events->dispatch(new MessagesLogged($row->workspace_id, [new LoggedMessage(
                messageId: $row->id, numberId: $number->id, direction: Direction::Outbound, contactPhone: $to->digits, type: $logged->type(),
                at: $row->created_at ?? now(), preview: OutgoingMessages::preview($logged), automatic: true,
            )]));
            $this->jobs->dispatch((new SendOutgoingSecretMessage($row->id, $to, $message, numberId: $number->id))->goodUntil($goodUntil));

            return $row;
        });
    }

    /** Same, for callers outside this module that only hold the number's id. */
    public function fromNumber(string $numberId, PhoneNumber $to, OutgoingMessage $message, ?string $replyTo = null, ?string $sentBy = null, bool $automatic = false, ?string $apiKeyId = null, ?DateTimeInterface $goodUntil = null): Message
    {
        return $this->handle(WhatsAppNumber::query()->findOrFail($numberId), $to, $message, $replyTo, $sentBy, $automatic, $apiKeyId, $goodUntil);
    }
}
