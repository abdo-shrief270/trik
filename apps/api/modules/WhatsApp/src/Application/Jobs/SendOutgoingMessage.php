<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Events\EventPublisher;
use App\Support\Queue\InOrder;
use App\Support\Queue\TakeTurn;
use App\Support\Queue\Turn;
use App\Support\Queue\Turns;
use App\Support\Queue\WaitsItsTurn;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Facades\Cache;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Application\MediaObject;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Domain\MediaStatus;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\LateReceipts;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendRate;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\MediaMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Throwable;

/**
 * Sends one queued message. Retries throttling and outages with backoff; gives up on permanent errors. Not final: a
 * message carrying a secret goes through SendOutgoingSecretMessage (the same, encrypted on the queue).
 *
 * The messages to one customer from one number leave in the order they were written (Turns): the next one waits until
 * this one is sent or has failed. One that keeps failing holds the others for HOLD_SECONDS at most (five or six tries),
 * and is then marked failed (FailOvertakenMessage), so it never leaves after a later one. With nothing waiting behind it,
 * it has all its tries (about 45 minutes).
 *
 * A pause Meta puts on the number is nobody's failure: it spends neither the hold nor a try (waitOut()), however often a
 * campaign on the same number brings the next one. `whatsapp:sweep` ends it: queued for two hours is failed.
 *
 * **Too late.** Whatever kept it (a killed process, a queue that stood still, a pause), a message that no longer makes sense isn't sent but
 * marked failed (`send-too-late`): after LATE_SECONDS, or after the time its writer gave (goodUntil(): a code's life, ten minutes for an automatic answer).
 */
class SendOutgoingMessage implements InOrder, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use WaitsItsTurn;

    /** Long enough for WhatsApp being slow or down for some minutes: then the later messages would fail too, and giving up the first gains nothing. */
    public const int HOLD_SECONDS = 600;

    /** A message is never sent later than this after it was written. `whatsapp:sweep` marks those that nobody sends. */
    public const int LATE_SECONDS = 7200;

    public const string TOO_LATE = 'send-too-late';

    /** Seconds between tries. */
    private const array BACKOFF = [10, 30, 60, 120, 300, 900, 1200];

    /** What is left of them, in a copy that waited (comeBack()). */
    public int $tries = 8;

    /** Unix time after which it isn't worth sending; null: LATE_SECONDS alone. Not in the jobs of the release before. */
    public ?int $goodUntil = null;

    public function __construct(
        public readonly string $messageId,
        public readonly PhoneNumber $to,
        public readonly OutgoingMessage $message,
        public readonly ?string $replyTo = null,
        // the sending number (null in a job queued by the release before: it keeps no order)
        public readonly ?string $numberId = null,
    ) {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    public function goodUntil(?DateTimeInterface $at): static
    {
        $this->goodUntil = $at?->getTimestamp();

        return $this;
    }

    public static function lane(string $numberId, string $phone): string
    {
        return "send:{$numberId}:{$phone}";
    }

    public function turn(): ?Turn
    {
        return ($this->numberId ?? null) === null ? null : new Turn(self::lane($this->numberId, $this->to->digits), $this->messageId, self::HOLD_SECONDS, exact: true);
    }

    /** @return list<int> seconds between attempts; a copy goes on where the first one was */
    public function backoff(): array
    {
        return array_slice(self::BACKOFF, max(0, count(self::BACKOFF) + 1 - $this->tries));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // credentials no key can read (#362) don't get better with retries: fail now, once
        return [new TakeTurn, new FailOnException([UnreadableSecret::class])];
    }

    public function handle(ProviderRegistry $providers, EventPublisher $events): void
    {
        // Two copies of this job must never send at the same time (redelivery after a timeout).
        $lock = Cache::lock('whatsapp-send:'.$this->messageId, 120, $this->job?->uuid());

        if (! $lock->get() && ! $this->takeBack($lock)) {
            $this->release(30);

            return;
        }

        try {
            $this->send($providers, $events);
        } finally {
            $lock->release();
        }
    }

    /**
     * This very job had the lock before, and its worker was killed (RecoveringRedisQueue gives it out again only then). Never on its first
     * run: then a copy of it has the lock (StoredJobs can queue one twice after ten minutes) and may be at the provider.
     */
    private function takeBack(Lock $lock): bool
    {
        return $this->attempts() > 1 && $lock->release() && $lock->get();
    }

    private function send(ProviderRegistry $providers, EventPublisher $events): void
    {
        $row = Message::query()->find($this->messageId);

        if ($row === null || $row->status !== MessageStatus::Queued) {
            return; // already sent or cancelled: never send twice
        }

        if ($this->isTooLate($row)) {
            $row->forceFill(['error' => ['message' => 'It could not be sent in time, and is too late now. Send it again if it still matters.', 'retryable' => false, 'http_status' => null, 'code' => self::TOO_LATE]])->save();
            $this->markFailed($row, $events);

            return;
        }

        $number = WhatsAppNumber::query()->findOrFail($row->number_id);
        // the number is paused after a throttle (#330, SendRate): wait it out without spending an attempt at the provider
        if (($cooling = SendRate::coolingFor($number->id)) > 0) {
            $this->waitOut($cooling);

            return;
        }
        $message = $this->message;
        $file = null;
        if ($message instanceof MediaMessage && $message->fileId !== null) {
            $file = $this->scanned($message->fileId, $row, $events);
            if ($file === null) {
                return; // waiting for the scan (a fresh job queued), or failed for good
            }
        }
        $headerFile = null;
        // isset: a message queued by the release before has no such property (unserialized, uninitialised)
        if ($message instanceof ButtonsMessage && isset($message->headerImageFileId)) {
            $headerFile = $this->headerImage($message->headerImageFileId);
            if ($headerFile === false) {
                return; // waiting for the scan (a fresh job queued)
            }
            if ($headerFile === null) {
                $message = $message->withoutHeaderImageFile(); // the picture can't be sent: the buttons still go
            }
        }
        // tried before, and nobody knows how it ended (its worker was killed, or no answer came): when WhatsApp has reported on it meanwhile, it was sent
        if ($row->attempts > 0 && app(LateReceipts::class)->has($row->id)) {
            return;
        }
        $row->increment('attempts');

        try {
            if ($message instanceof ButtonsMessage && $headerFile instanceof MediaObject) {
                $message = $message->withHeaderImageId($this->providerMediaId($headerFile, $number, $providers));
            }
            if ($message instanceof MediaMessage && $file !== null) {
                // a voice recording the scan couldn't convert (WebM) goes as a document: WhatsApp has no WebM audio
                $kind = $message->kind === 'document' ? 'document' : $file->sendableKind()->value;
                $message = $message->withMediaId($this->providerMediaId($file, $number, $providers), $kind, $file->filename);
            }
            $adapter = $providers->for($number->toConnected());
            // the number's rate is shared with a campaign the Go dispatcher sends (ADR 0017); paused meanwhile: not sent,
            // no attempt spent
            if (($wait = SendRate::turn($number->id)) > 0) {
                $row->decrement('attempts');
                $this->waitOut($wait);

                return;
            }
            $result = $adapter->send($this->to, $message, $this->replyTo, $row->id);
        } catch (ProviderRequestFailed $e) {
            $row->forceFill(['error' => $e->toArray()])->save();

            if (! $e->retryable) {
                $this->markFailed($row, $events);
                $this->fail($e);

                return;
            }
            // throttled: pause the number for the provider's Retry-After and try this one again then. "Too many to this
            // customer" is about this message, so it spends a try; the other limits are the number's, a campaign's as a rule
            if ($e->throttled()) {
                $wait = SendRate::throttled($number->id, $e, $row->attempts);
                if ($e->providerCode !== '131056') {
                    $this->waitOut($wait);

                    return;
                }
                if ($this->attempts() < $this->tries) {
                    app(Turns::class)->extendHold($wait);
                    $this->release($wait);

                    return;
                }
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

    private function isTooLate(Message $row): bool
    {
        $now = now()->getTimestamp();

        return ($this->goodUntil !== null && $now >= $this->goodUntil) || ($row->created_at !== null && $now - $row->created_at->getTimestamp() >= self::LATE_SECONDS);
    }

    /**
     * A file stored in Trik (#65) is sent only once its scan says clean. Pending: this job comes back in 10 seconds (a
     * fresh job, no attempt spent), for up to 15 minutes. Infected, failed or deleted: the message fails for good.
     */
    private function scanned(string $fileId, Message $row, EventPublisher $events): ?MediaObject
    {
        $file = app(MediaLibrary::class)->find($fileId);
        $error = match (true) {
            $file === null, $file->status === MediaStatus::Deleted => ['media-deleted', 'The file is no longer stored.'],
            $file->status === MediaStatus::Infected => ['media-quarantined', 'A virus was found in the file: it was not sent.'],
            $file->status === MediaStatus::Failed => ['media-scan-failed', 'The file could not be checked for viruses: it was not sent.'],
            $file->status === MediaStatus::Pending && ($file->createdAt === null || now()->subMinutes(15)->greaterThan($file->createdAt)) => ['media-scan-failed', 'The virus check took too long: the file was not sent.'],
            default => null,
        };
        if ($error !== null) {
            $row->forceFill(['error' => ['message' => $error[1], 'retryable' => false, 'http_status' => null, 'code' => $error[0]]])->save();
            $this->markFailed($row, $events);

            return null;
        }
        if ($file->status === MediaStatus::Pending) {
            $this->comeBack(10);

            return null;
        }

        return $file;
    }

    /**
     * A buttons message's stored header image (a product's picture): the clean image; false while its scan is pending
     * (this job comes back in 10 seconds, as for a file, for up to 15 minutes); null when it can't be sent (gone,
     * infected, unscanned, not an image), and then the message goes without it rather than failing.
     */
    private function headerImage(string $fileId): MediaObject|false|null
    {
        $file = app(MediaLibrary::class)->find($fileId);
        if ($file === null || $file->kind !== MediaKind::Image) {
            return null;
        }
        if ($file->status === MediaStatus::Clean) {
            return $file;
        }
        if ($file->status === MediaStatus::Pending && $file->createdAt !== null && now()->subMinutes(15)->lessThanOrEqualTo($file->createdAt)) {
            $this->comeBack(10);

            return false;
        }

        return null;
    }

    /** The number is paused: come back after that. Nothing is spent, neither a try nor the line's patience. */
    private function waitOut(int $seconds): void
    {
        app(Turns::class)->extendHold($seconds);
        // `sync` can't wait: a copy would run at once, again and again
        $this->job instanceof RedisJob ? $this->comeBack($seconds) : $this->release($seconds);
    }

    /** A fresh copy of this job later, with the tries it has left (this run is none); the message keeps its turn. */
    private function comeBack(int $seconds): void
    {
        $this->keepsTurn = true;
        $copy = static::dispatch($this->messageId, $this->to, $this->message, $this->replyTo, $this->numberId ?? null)->delay($seconds);
        $copy->getJob()->tries = max(1, $this->tries - $this->attempts() + 1);
        $copy->getJob()->goodUntil = $this->goodUntil;
    }

    /** Uploaded to the provider once per number: the media id is reused for 25 days (Meta keeps it 30). */
    private function providerMediaId(MediaObject $file, WhatsAppNumber $number, ProviderRegistry $providers): string
    {
        $library = app(MediaLibrary::class);
        $mediaId = $library->providerId($file->id, $number->id);
        if ($mediaId !== null) {
            return $mediaId;
        }
        $stream = $library->readStream($file->id);
        try {
            $mediaId = $providers->for($number->toConnected())->uploadMedia($file->mime, $file->filename, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $library->rememberProviderId($file->id, $number->id, $mediaId);

        return $mediaId;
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
