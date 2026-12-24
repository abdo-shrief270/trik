<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Currency;
use Modules\Commerce\Application\Sheets\A1;
use Modules\Commerce\Application\Sheets\SheetColumns;
use Modules\Commerce\Application\Sheets\SheetsClient;
use Modules\Commerce\Application\Sheets\SheetStatus;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Domain\OrderStatus;

/**
 * One sync of a Google Sheets store (#120), set-based: one read of the order-number and status columns, at most one
 * batch of cell updates and one append.
 *
 *  1. **Sheet → Trik** (read_status): a status cell that no longer says what Trik last wrote was changed by a person.
 *     It wins: the order moves to it if the move is allowed (shown on the order's timeline); an unknown word or a move
 *     that isn't allowed is left alone and shown as `sheet-invalid-status`.
 *  2. **Trik → sheet**: an order whose status changed in Trik since the last write, and whose cell nobody touched, gets
 *     the new status written.
 *  3. **New orders** (write_orders): orders created since the last sync are added as rows, oldest first.
 * Rows are found by the order number, so sorting and filtering the sheet is safe; a row deleted in the sheet is
 * simply not updated any more.
 */
final class SyncGoogleSheet implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 600;

    public function __construct(public readonly string $workspaceId, public readonly string $storeId)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'commerce-sheets-sync:'.$this->storeId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(TenantContext $context, SheetsClient $client, OrderReader $orders, ManageOrder $manage): void
    {
        $context->run($this->workspaceId, function () use ($client, $orders, $manage): void {
            $store = Store::query()->find($this->storeId);
            $config = $store === null ? [] : $store->config;
            if ($store === null || $store->status !== StoreStatus::Active || $store->access_token === null || ! isset($config['spreadsheet_id'], $config['sheet'], $config['columns'])) {
                return;
            }
            /** @var array<string, string> $columns */
            $columns = $config['columns'];
            if (SheetColumns::problem($columns) !== null) {
                StoreHealth::failed($store, 'sheet-columns-invalid');

                return;
            }
            $id = (string) $config['spreadsheet_id'];
            $sheet = (string) $config['sheet'];
            $language = ($config['language'] ?? 'ar') === 'en' ? 'en' : 'ar';
            $store->update(['backfill' => [...$store->backfill, 'status' => 'running', 'started_at' => now()->toIso8601String()]]);

            try {
                $invalid = $this->sync($store, $client, $orders, $manage, $id, $sheet, $columns, $language);
            } catch (StoreCallFailed $e) {
                StoreHealth::failed($store, $e->reason ?? 'store-error', $e->getMessage());
                $store->update(['backfill' => [...$store->backfill, 'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300), 'finished_at' => now()->toIso8601String()]]);
                if ($e->unauthorized) {
                    StoreHealth::afterFailure($store, $e, $this); // access removed in Google: the store is marked uninstalled
                } elseif ($e->retryAfter !== null) {
                    $this->release($e->retryAfter);
                }

                return;
            }

            $store->update(['backfill' => [...$store->backfill, 'status' => 'done', 'error' => null, 'finished_at' => now()->toIso8601String()]]);
            if ($invalid !== []) {
                StoreHealth::failed($store, 'sheet-invalid-status', implode(', ', array_slice($invalid, 0, 10)));
            } else {
                StoreHealth::ok($store);
            }
        });
    }

    /**
     * @param  array<string, string>  $columns
     * @return list<string> order numbers whose status cell couldn't be applied
     */
    private function sync(Store $store, SheetsClient $client, OrderReader $orders, ManageOrder $manage, string $id, string $sheet, array $columns, string $language): array
    {
        [$numbers, $statuses] = $client->read($store, $id, [A1::column($sheet, $columns['order_number']), A1::column($sheet, $columns['status'])]);
        $rowOf = []; // order number => [row, status cell]
        foreach ($numbers as $i => $cells) {
            $number = trim((string) ($cells[0] ?? ''));
            if ($number !== '' && $i > 0 && ! isset($rowOf[$number])) {
                $rowOf[$number] = [$i + 1, trim((string) ($statuses[$i][0] ?? ''))];
            }
        }

        $tracked = DB::table('commerce_sheet_rows')->where('store_id', $store->id)->get(['order_id', 'order_number', 'written_status']);
        $current = $orders->statuses(array_values(array_map(fn (object $r): string => (string) $r->order_id, $tracked->all())));
        $invalid = [];
        $cells = [];
        $written = []; // order id => status value now in the sheet
        foreach ($tracked as $r) {
            $orderId = (string) $r->order_id;
            $now = $current[$orderId] ?? null;
            $at = $rowOf[(string) $r->order_number] ?? null;
            if ($now === null || $at === null) {
                continue; // the order is gone, or its row was deleted from the sheet
            }
            [$row, $cell] = $at;
            $was = OrderStatus::from((string) $r->written_status);
            $typed = $cell === '' ? null : SheetStatus::parse($cell);
            $personChanged = $cell !== '' && $typed !== $was;

            if ($personChanged && $store->setting('read_status')) {
                if ($typed === null || ($typed !== $now && ! $now->canMoveTo($typed))) {
                    $invalid[] = (string) $r->order_number;

                    continue;
                }
                if ($typed !== $now) {
                    try {
                        $manage->moveById($orderId, $typed, null, 'agent', 'Google Sheets'); // on the timeline with this reason
                    } catch (Problem) {
                        $invalid[] = (string) $r->order_number; // e.g. the address must be fixed before confirming

                        continue;
                    }
                }
                $written[$orderId] = $typed->value;

                continue;
            }
            if (! $personChanged && $now !== $was) {
                $cells[A1::cell($sheet, $columns['status'], $row)] = SheetStatus::label($now, $language);
                $written[$orderId] = $now->value;
            }
        }
        if ($cells !== []) {
            $client->update($store, $id, $cells);
        }

        // new orders, oldest first
        if ($store->setting('write_orders')) {
            /** @var array{created_at: string, id: string}|null $cursor */
            $cursor = $store->config['cursor'] ?? null;
            $new = $orders->createdAfter($cursor, (int) config('commerce.sheets.rows_per_sync', 200));
            $rows = [];
            $insert = [];
            foreach ($new as $o) {
                if (isset($rowOf[$o['number']])) {
                    continue; // already in the sheet (written by a previous sync that didn't save its cursor)
                }
                $rows[] = SheetColumns::row($columns, [
                    'order_number' => $o['number'], 'placed_at' => str_replace('T', ' ', substr($o['placed_at'], 0, 16)), 'customer_name' => (string) $o['customer_name'],
                    'phone' => '+'.$o['customer_phone'], 'address' => (string) $o['address'], 'governorate' => (string) $o['governorate'],
                    'items' => $o['items'], 'total' => Currency::plain((int) $o['total'], $o['currency']).' '.$o['currency'],
                    'payment' => $o['payment_method'] === 'cod' ? ($language === 'en' ? 'Cash on delivery' : 'الدفع عند الاستلام') : ($language === 'en' ? 'Paid' : 'مدفوع'),
                    'status' => SheetStatus::label($o['status'], $language), 'tracking' => (string) $o['tracking_number'],
                ]);
                $insert[] = ['workspace_id' => $store->workspace_id, 'store_id' => $store->id, 'order_id' => $o['id'], 'order_number' => mb_substr($o['number'], 0, 64), 'written_status' => $o['status']->value, 'written_at' => now()];
            }
            if ($rows !== []) {
                $client->append($store, $id, $sheet, $rows);
                DB::table('commerce_sheet_rows')->insertOrIgnore($insert);
            }
            if ($new !== []) {
                $last = end($new);
                $store->update(['config' => [...$store->config, 'cursor' => ['created_at' => $last['created_at'], 'id' => $last['id']]]]);
            }
        }

        foreach ($written as $orderId => $status) {
            DB::table('commerce_sheet_rows')->where('store_id', $store->id)->where('order_id', $orderId)->update(['written_status' => $status, 'written_at' => now()]);
        }

        return $invalid;
    }
}
