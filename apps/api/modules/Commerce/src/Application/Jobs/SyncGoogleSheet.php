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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Sheets\A1;
use Modules\Commerce\Application\Sheets\SheetColumns;
use Modules\Commerce\Application\Sheets\SheetsClient;
use Modules\Commerce\Application\Sheets\SheetStatus;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Application\WriteBack\WriteRefused;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderTimeline;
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
 *     So do its items, total, payment and address when they were changed with the customer (AGREED): a cell a person edited
 *     is left alone, and the order's timeline says the sheet wasn't updated.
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
     * @param  'ar'|'en'  $language
     * @return list<string> order numbers whose status cell couldn't be applied
     */
    private function sync(Store $store, SheetsClient $client, OrderReader $orders, ManageOrder $manage, string $id, string $sheet, array $columns, string $language): array
    {
        $agreed = array_values(array_filter(SheetColumns::AGREED, fn (string $f): bool => isset($columns[$f])));
        $read = $client->read($store, $id, array_map(fn (string $f): string => A1::column($sheet, $columns[$f]), ['order_number', 'status', ...$agreed]));
        [$numbers, $statuses] = $read;
        $rowOf = []; // order number => [row, status cell]
        foreach ($numbers as $i => $cells) {
            $number = trim((string) ($cells[0] ?? ''));
            if ($number !== '' && $i > 0 && ! isset($rowOf[$number])) {
                $rowOf[$number] = [$i + 1, trim((string) ($statuses[$i][0] ?? ''))];
            }
        }

        $tracked = DB::table('commerce_sheet_rows')->where('store_id', $store->id)->get(['order_id', 'order_number', 'written_status', 'written_cells']);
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
        [$changed, $remember, $told, $kept] = $this->agreed($store, $tracked, $rowOf, $orders, $sheet, $columns, array_combine($agreed, array_slice($read, 2, count($agreed))), $language);
        $cells += $changed;
        if ($cells !== []) {
            $client->update($store, $id, $cells);
        }
        foreach (array_chunk($remember, 500) as $rows) {
            DB::table('commerce_sheet_rows')->upsert($rows, ['store_id', 'order_id'], ['written_cells']);
        }
        foreach ($told as $orderId) {
            OrderTimeline::add($orderId, 'store_updated', null, ['store' => 'sheets', 'what' => ['items']]);
        }
        foreach ($kept as $orderId) {
            OrderTimeline::add($orderId, 'store_update_failed', null, ['store' => 'sheets', 'what' => 'items', 'reason' => WriteRefused::CHANGED]);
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
                $values = SheetColumns::values($o, $language);
                $rows[] = SheetColumns::row($columns, [...$values, 'status' => SheetStatus::label($o['status'], $language)]);
                $insert[] = ['workspace_id' => $store->workspace_id, 'store_id' => $store->id, 'order_id' => $o['id'], 'order_number' => mb_substr($o['number'], 0, 64), 'written_status' => $o['status']->value, 'written_at' => now(),
                    'written_cells' => json_encode(self::remembered($o['id'], array_intersect_key($values, array_flip(SheetColumns::AGREED))), JSON_THROW_ON_ERROR)];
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

    /**
     * The cells of the orders changed in Trik with their customers (items, total, payment, address).
     *
     * @param  Collection<int, \stdClass>  $tracked
     * @param  array<string, array{0: int, 1: string}>  $rowOf  order number => its row
     * @param  array<string, string>  $columns
     * @param  array<string, list<list<string>>>  $now  field => the column's cells
     * @param  'ar'|'en'  $language
     * @return array{0: array<string, string>, 1: list<array<string, mixed>>, 2: list<string>, 3: list<string>} the cells to
     *                                                                                                          write, the rows' new `written_cells`, the orders whose cells are written, and those a person's cell was kept of
     */
    private function agreed(Store $store, Collection $tracked, array $rowOf, OrderReader $orders, string $sheet, array $columns, array $now, string $language): array
    {
        $changed = $now === [] ? [] : $orders->changedInTrik(array_values(array_map(fn (object $r): string => (string) $r->order_id, $tracked->all())));
        $cells = $remember = $told = $kept = [];
        foreach ($tracked as $r) {
            $row = $rowOf[(string) $r->order_number][0] ?? null;
            $orderId = (string) $r->order_id;
            $written = is_string($r->written_cells) ? (array) json_decode($r->written_cells, true) : null;
            if ($row === null || $now === [] || ($written !== null && ! isset($changed[$orderId]))) {
                continue;
            }
            $agreed = isset($changed[$orderId]) ? array_intersect_key(SheetColumns::values($changed[$orderId], $language), $now) : null;
            $in = array_map(fn (array $column): string => trim((string) ($column[$row - 1][0] ?? '')), $now);
            if ($written === null) {
                // a row from before Trik kept these cells: what is there now is where they start; one whose order had
                // already changed may have been corrected by hand, and stays as it is
                $new = self::remembered($orderId, $agreed ?? $in);
            } else {
                $new = $written;
                $seen = self::remembered($orderId, $in);
                foreach (self::remembered($orderId, $agreed ?? []) as $field => $cell) {
                    if ($cell === ($written[$field] ?? null)) {
                        continue;
                    }
                    $new[$field] = $cell;
                    $value = $agreed[$field] ?? '';
                    if ($seen[$field] === ($written[$field] ?? self::remembered($orderId, [$field => ''])[$field])) {
                        $cells[A1::cell($sheet, $columns[$field], $row)] = $value;
                        $told[$orderId] = $orderId;
                    } elseif ($in[$field] !== trim($value)) {
                        $kept[$orderId] = $orderId;
                    }
                }
                if ($new === $written) {
                    continue;
                }
            }
            $remember[] = ['workspace_id' => $store->workspace_id, 'store_id' => $store->id, 'order_id' => $orderId, 'order_number' => (string) $r->order_number,
                'written_status' => (string) $r->written_status, 'written_at' => now(), 'written_cells' => json_encode($new, JSON_THROW_ON_ERROR)];
        }

        return [$cells, $remember, array_values($told), array_values($kept)];
    }

    /**
     * What `written_cells` keeps: fingerprints, salted with the order. They tell whether a cell is as Trik left it, and hold
     * no copy of the customer's address that a deletion request would have to find.
     *
     * @param  array<string, string>  $cells
     * @return array<string, string>
     */
    private static function remembered(string $orderId, array $cells): array
    {
        return array_map(fn (string $text): string => substr(hash('sha256', $orderId.'|'.trim($text)), 0, 32), $cells);
    }
}
