<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Inbox\Application\Channels;
use Modules\Media\Application\Exceptions\MediaRefused;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;
use Modules\WhatsApp\Application\Exceptions\MediaTooLarge;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Throwable;

/**
 * Downloads the files of inbound messages (#65), queued by the webhook batch after it commits (never inline: the batch
 * stays a fixed number of queries). Each file is fetched from the provider with a fresh lookup (its download URL works
 * for 5 minutes), stored on the media disk, scanned, and attached to its message (`attachment_id`). Provider media ids
 * expire (Meta: 30 days): an id the provider no longer knows marks the file `expired`; one over the size limit
 * `too_large`. A provider outage retries the job with backoff (files already stored are skipped) and, after the last
 * try, marks what is left `failed`.
 */
final class FetchInboundMedia implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const PER_JOB = 10;

    /** Meta keeps an inbound file this long. */
    private const EXPIRES_DAYS = 30;

    public int $tries = 5;

    public int $timeout = 300;

    /** @param list<array{message_id: string, created_at: string, number_id: string, media_id: string, type: string, filename: string|null, received_at: string}> $items */
    public function __construct(public readonly array $items)
    {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(ProviderRegistry $providers, MediaLibrary $library, TenantContext $tenant, Realtime $realtime): void
    {
        $workspace = $tenant->require();
        if (! Features::enabled('media', $workspace)) {
            $this->mark($this->items, 'not_downloaded');

            return;
        }

        $retry = null;
        $done = [];
        foreach ($this->items as $item) {
            try {
                $status = $this->fetch($item, $providers, $library);
            } catch (ProviderRequestFailed $e) {
                if ($e->retryable) {
                    $retry = $e;

                    continue;
                }
                $status = 'expired'; // the provider no longer has it (an expired id) or refuses it for good
                $this->mark([$item], $status);
            } catch (UnreadableSecret $e) {
                report($e);
                $status = 'failed';
                $this->mark([$item], $status);
            }
            if ($status !== null) {
                $done[] = ['message_id' => $item['message_id'], 'status' => $status];
            }
        }

        if ($done !== []) {
            $realtime->publish(array_map(fn (array $d): array => ['channel' => Channels::inbox($workspace), 'data' => ['type' => 'message.attachment', ...$d]], $done));
        }
        if ($retry !== null) {
            throw $retry; // retried with backoff; files stored meanwhile are skipped
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->mark($this->items, 'failed');
    }

    /**
     * @param  array{message_id: string, created_at: string, number_id: string, media_id: string, type: string, filename: string|null, received_at: string}  $item
     * @return string|null the attachment's state, or null when nothing changed (already stored)
     */
    private function fetch(array $item, ProviderRegistry $providers, MediaLibrary $library): ?string
    {
        $message = Message::query()->where('id', $item['message_id'])->where('created_at', $item['created_at'])->first(['id', 'body', 'created_at']);
        if ($message === null || $message->attachmentId() !== null) {
            return null;
        }
        $kind = MediaKind::tryFrom($item['type']);
        if ($kind === null || Carbon::parse($item['received_at'])->lt(now()->subDays(self::EXPIRES_DAYS))) {
            $this->mark([$item], 'expired');

            return 'expired';
        }
        $number = WhatsAppNumber::query()->find($item['number_id']);
        if ($number === null) {
            $this->mark([$item], 'expired');

            return 'expired';
        }

        $file = null;
        try {
            $file = $providers->for($number->toConnected())->downloadMedia($item['media_id'], $library->maxBytes($kind));
            // a Lab number's files are Trik's own fixed bytes (ADR 0014): no scanner run for them
            $lab = $number->provider === Provider::Lab;
            $stored = $file->path !== null
                ? $library->storeInboundFile($file->path, $kind, $item['filename'], synthetic: $lab)
                : $library->storeInbound($file->contents, $kind, $item['filename'], synthetic: $lab);
        } catch (MediaTooLarge|MediaRefused) {
            $this->mark([$item], 'too_large');

            return 'too_large';
        } catch (Problem $e) {
            if ($e->problemCode !== 'media-quota-reached') {
                throw $e;
            }
            $this->mark([$item], 'quota_reached');

            return 'quota_reached';
        } finally {
            if ($file?->path !== null) {
                @unlink($file->path); // the download's temporary copy (the stored file is on the media disk)
            }
        }

        // only if no other run attached a file meanwhile (a job outliving the queue's retry_after runs twice): the
        // second copy is deleted, so the message keeps one file and the workspace's usage counts it once
        $attached = DB::transaction(function () use ($item, $stored, $library): bool {
            if ($this->update($item, ['attachment_id' => $stored->id, 'attachment_status' => 'stored'], onlyPending: true) === 0) {
                return false;
            }
            $library->attach($stored->id, $item['message_id']);

            return true;
        });
        if (! $attached) {
            $library->delete([$stored->id]);

            return null;
        }
        Log::info('whatsapp.media_stored', ['message_id' => $item['message_id'], 'media_id' => $stored->id, 'bytes' => $stored->size]);

        return 'stored';
    }

    /**
     * Settles the files still on their way (`downloading`). A file already stored (an `attachment_id`, whatever run stored
     * it: a job outliving the queue's retry_after runs twice) or already settled (`expired`, `too_large`, `quota_reached`,
     * `failed`, `not_downloaded`) keeps its state: a late run or the last try's `failed()` never relabels it.
     *
     * @param  list<array{message_id: string, created_at: string}>  $items
     */
    private function mark(array $items, string $status): void
    {
        foreach ($items as $item) {
            $this->update($item, ['attachment_status' => $status], onlyPending: true, onlyDownloading: true);
        }
    }

    /**
     * @param  array{message_id: string, created_at: string}  $item
     * @param  array<string, string>  $fields
     */
    private function update(array $item, array $fields, bool $onlyPending = false, bool $onlyDownloading = false): int
    {
        // the partition key (created_at) with the id: the update touches one partition
        return DB::update(
            'update whatsapp_messages set body = body || ?::jsonb, updated_at = now() where id = ? and created_at = ?'
                .($onlyPending ? " and body->>'attachment_id' is null" : '')
                .($onlyDownloading ? " and coalesce(body->>'attachment_status', 'downloading') = 'downloading'" : ''),
            [json_encode($fields, JSON_THROW_ON_ERROR), $item['message_id'], $item['created_at']],
        );
    }
}
