<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Jobs;

use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Str;
use Modules\Channels\Application\MetaInbound;
use Modules\Channels\Infrastructure\Models\MetaEvent;
use Throwable;

/** One stored Meta delivery, processed in its workspace (queued with it). Retried; after the last try it is `failed`. */
final class ProcessMetaEvent implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120, 600];

    /** @param string|null $workspaceId the workspace it was queued in (the queue carries it too; failed() runs after it is cleared) */
    public function __construct(public readonly string $eventId, public readonly ?string $workspaceId = null) {}

    public function handle(MetaInbound $inbound): void
    {
        $event = MetaEvent::query()->where('status', 'pending')->find($this->eventId);
        if ($event === null) {
            return; // done already (a retry after a crash), or pruned
        }
        $event->increment('attempts');
        $status = $inbound->process($event);
        $event->update(['status' => $status, 'processed_at' => now(), 'error' => null]);
    }

    public function failed(Throwable $e): void
    {
        $write = function () use ($e): void {
            MetaEvent::query()->whereKey($this->eventId)->update(['status' => 'failed', 'error' => Str::limit(class_basename($e).': '.$e->getMessage(), 290), 'processed_at' => now()]);
        };
        $this->workspaceId === null ? $write() : app(TenantContext::class)->run($this->workspaceId, $write);
    }
}
