<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Connectors;

use Modules\Commerce\Application\Jobs\SyncGoogleSheet;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreWebhookEvent;

/**
 * Google Sheets (#120): orders written out as rows, statuses read back, on a schedule (commerce:sheets-sync, every
 * `commerce.sheets.sync_minutes`). Google doesn't push changes, so nothing arrives as a webhook.
 */
final class SheetsConnector implements StoreConnector
{
    public function platform(): Platform
    {
        return Platform::Sheets;
    }

    public function capabilities(): array
    {
        return ['orders_out', 'status_in'];
    }

    public function handle(StoreWebhookEvent $event, Store $store): string
    {
        return 'ignored:topic';
    }

    public function writeBack(string $workspaceId, string $orderId, string $what): void
    {
        // statuses reach the sheet on the next sync
    }

    public function backfill(Store $store): void
    {
        if (! isset($store->config['spreadsheet_id'])) {
            throw new BackfillUnsupported('sheet-not-set-up', 'Choose the spreadsheet first.');
        }
        $store->update(['backfill' => [...$store->backfill, 'status' => 'queued']]);
        SyncGoogleSheet::dispatch($store->workspace_id, $store->id);
    }
}
