<?php

declare(strict_types=1);

namespace Modules\Billing\Application\Jobs;

use App\Support\Queue\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Billing\Application\BillingNotifier;
use Modules\Billing\Application\DataExports;
use Modules\Billing\Domain\ExportStatus;

/** Builds a workspace's data export (#153) in its workspace (QueueTenancy), then emails the requester. */
final class BuildDataExport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly string $exportId)
    {
        $this->onQueue(LongQueue::name());
    }

    public function handle(DataExports $exports, BillingNotifier $notifier): void
    {
        $export = $exports->build($this->exportId);
        if ($export !== null && $export->status === ExportStatus::Ready && $export->wasChanged('status')) {
            $notifier->tell($export->workspace_id, 'export_ready', ['export' => $export->id, 'expires' => (string) $export->expires_at?->toIso8601String()], $export->requested_by);
        }
    }
}
