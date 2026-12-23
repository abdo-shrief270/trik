<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Csv\CsvWriter;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Profit\OrderProfits;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Addresses\Application\Places;
use Modules\Addresses\Domain\Currency;
use Modules\Orders\Application\Jobs\BuildOrderExport;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderExport;
use Modules\Orders\Infrastructure\Models\OrderItem;
use Modules\Orders\Infrastructure\Notifications\OrderExportReady;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\WorkspaceLocale;
use RuntimeException;
use Throwable;

/**
 * CSV exports of the orders list and the confirmation board (W3, W5), under the same rules as the contacts export (#78):
 * built in the queue in id order (chunks of 1,000, flat memory), at most `orders.exports.per_day` a day per workspace and
 * `max_rows` rows, kept `ttl_hours`; the requester is emailed a link to the orders page, where they download it signed
 * in. Cells a spreadsheet would run as a formula are quoted (CsvWriter). Requests and downloads are audited. Phones are
 * in clear, and the profit column is there, only while the requester may still see them when the file is built; the file is
 * downloaded only by people who may see what it holds (`authorizeDownload`).
 */
final class OrderExports
{
    public const array KINDS = ['orders', 'board'];

    private const string FOLDER = 'order-exports';

    private const array COLUMNS = ['number', 'placed_at', 'status', 'customer_name', 'customer_phone', 'city', 'address', 'items', 'payment_method', 'currency',
        'subtotal', 'shipping', 'discount', 'total', 'cod_amount', 'deposit_status', 'deposit_paid', 'risk_score', 'source', 'courier', 'tracking_number', 'delivery_status', 'confirmed_at'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly OrderListFilters $listFilters,
        private readonly BoardFilters $boardFilters,
        private readonly OrderProfits $profits,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  'orders'|'board'  $kind
     * @param  array<string, mixed>  $filters  normalized by the kind's own filters (the board's with its `stage`)
     *
     * @throws Problem 429 export-limit
     */
    public function request(string $userId, string $kind, array $filters): OrderExport
    {
        $perDay = max(1, (int) config('orders.exports.per_day', 5));

        return DB::transaction(function () use ($userId, $kind, $filters, $perDay): OrderExport {
            // one request at a time per workspace: two at once can't pass the daily count
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['orders-export:'.$this->tenant->require()]);
            if (OrderExport::query()->where('created_at', '>=', now()->subDay())->count() >= $perDay) {
                throw Problem::make(429, 'export-limit', "At most {$perDay} order exports a day.");
            }
            $export = OrderExport::query()->create([
                'id' => (string) Str::uuid7(),
                'requested_by' => $userId,
                'kind' => $kind,
                'status' => 'queued',
                'filters' => (object) $filters,
                'disk' => (string) config('orders.exports.disk', 'local'),
            ]);
            BuildOrderExport::dispatch($export->id)->afterCommit();
            $this->audited('orders.export_requested', $userId, ['export_id' => $export->id, 'kind' => $kind, 'filters' => array_keys($filters)]);

            return $export;
        });
    }

    /** Builds the CSV (the job), then emails the requester. */
    public function build(string $exportId): ?OrderExport
    {
        $export = OrderExport::query()->find($exportId);
        if ($export === null || $export->status !== 'queued') {
            return $export;
        }
        $export->forceFill(['status' => 'running'])->save();
        $workspaceId = $this->tenant->require();
        $path = self::path($export);
        $tmp = tempnam(sys_get_temp_dir(), 'trik-orders-');
        $out = $tmp !== false ? fopen($tmp, 'w+') : false;
        if ($tmp !== false) {
            @unlink($tmp); // only the open handle keeps it: customers' data never stays behind, even when the worker is killed
        }

        try {
            if ($out === false) {
                throw new RuntimeException('No temporary file.');
            }
            // the requester's role may have changed since they asked: what they may see is checked now
            $access = $this->permissions->access($workspaceId, $export->requested_by);
            $may = fn (string $permission): bool => $access !== null && $this->registry->allows($access->grants, $permission);
            if (! $may('orders.orders.export')) {
                throw new RuntimeException('The requester may no longer export orders.');
            }
            $reveal = $may(PersonalDataMask::PERMISSION);
            $profit = Features::enabled('profit', $workspaceId) && $may('profit.finance.read');
            if (isset($export->filters['profit']) && ! $profit) {
                throw new RuntimeException('The requester may no longer see profit.');
            }

            fwrite($out, CsvWriter::BOM); // Excel reads Arabic as UTF-8 with the byte-order mark
            CsvWriter::row($out, [...self::COLUMNS, ...($profit ? ['net_profit', 'net_profit_currency', 'net_profit_estimated'] : [])]);
            $left = max(1, (int) config('orders.exports.max_rows', 200000));
            $rows = 0;
            $this->query($export)->chunkById(1000, function ($chunk) use ($out, $reveal, $profit, &$left, &$rows): bool {
                /** @var list<Order> $orders */
                $orders = array_slice(array_values($chunk->all()), 0, $left);
                $rows += $this->write($out, $orders, $reveal, $profit);
                $left -= count($orders);

                return $left > 0;
            });
            fflush($out);
            $size = (int) (fstat($out)['size'] ?? 0);
            rewind($out);
            if (Storage::disk($export->disk)->put($path, $out) === false) {
                throw new RuntimeException('The file could not be stored.');
            }
            // still wanted: a customer erased while it was built takes it back (forgetFiles). The filters may hold what the
            // person searched for (a name, a phone): nobody needs them once the file is there.
            $kept = OrderExport::query()->whereKey($export->id)->where('status', 'running')->update(['status' => 'ready', 'path' => $path, 'filters' => '{}',
                'with_phones' => $reveal, 'with_profit' => $profit, 'size' => $size, 'rows' => $rows, 'ready_at' => now(), 'expires_at' => now()->addHours(max(1, (int) config('orders.exports.ttl_hours', 72)))]);
            $export->refresh();
            if ($kept === 0) {
                Storage::disk($export->disk)->delete($path);

                return $export;
            }
        } catch (Throwable $e) {
            $this->failed($export->id, $e->getMessage());
            throw $e;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
        }
        $this->notify($export);

        return $export;
    }

    /** It could not be built (also when the queue gave up on it: a worker killed or past its time): nothing of it stays. */
    public function failed(string $exportId, string $error): void
    {
        $export = OrderExport::query()->whereIn('status', ['queued', 'running'])->find($exportId);
        if ($export === null) {
            return;
        }
        $export->forceFill(['status' => 'failed', 'path' => null, 'error' => mb_substr($error, 0, 255), 'filters' => (object) []])->save();
        Storage::disk($export->disk)->delete(self::path($export));
    }

    /**
     * May the current person download this file? It holds what its requester could see: phones in clear need
     * contacts.pii.view and the profit columns need profit, for whoever downloads it, today.
     *
     * @throws Problem 403 export-not-visible
     */
    public function authorizeDownload(OrderExport $export): void
    {
        if (($export->with_phones && ! PersonalDataMask::reveals()) || ($export->with_profit && ! $this->profits->visible())) {
            throw Problem::forbidden('export-not-visible', 'This file holds phones or profit you may not see. Make your own export.');
        }
    }

    /**
     * Deletes the files of this workspace's exports past their time, and closes the ones a lost worker left unfinished
     * for a day (the hourly command, inside the workspace).
     */
    public function expire(): int
    {
        foreach (OrderExport::query()->whereIn('status', ['queued', 'running'])->where('created_at', '<', now()->subDay())->limit(100)->pluck('id') as $id) {
            $this->failed((string) $id, 'Never finished.');
        }

        return $this->remove(OrderExport::query()->where('status', 'ready')->where('expires_at', '<=', now())->limit(100));
    }

    /**
     * A customer was erased or redacted: the files made before may still name them, and a search kept as a filter too.
     * Every export of the workspace goes (they can be made again; the ones waiting are built without the customer).
     */
    public function forgetFiles(): int
    {
        return $this->remove(OrderExport::query()->whereIn('status', ['running', 'ready']));
    }

    /**
     * Files no row leads to any more (their workspace was deleted, and its rows with it): every file older than an export
     * may be, on the exports' disk. Called once an hour, outside any workspace.
     */
    public static function sweep(): int
    {
        $disk = Storage::disk((string) config('orders.exports.disk', 'local'));
        $before = now()->subHours(max(1, (int) config('orders.exports.ttl_hours', 72)) + 24)->getTimestamp();
        $old = array_values(array_filter($disk->allFiles(self::FOLDER), fn (string $path): bool => $disk->lastModified($path) < $before));
        if ($old !== []) {
            $disk->delete($old);
        }

        return count($old);
    }

    /** @return array<string, mixed> */
    public function present(OrderExport $e): array
    {
        return [
            'id' => $e->id,
            'kind' => $e->kind,
            'status' => $e->status,
            'rows' => $e->rows,
            'size' => $e->size,
            'error' => $e->status === 'failed' ? 'export-failed' : null,
            'created_at' => $e->created_at?->utc()->toIso8601String(),
            'ready_at' => $e->ready_at?->utc()->toIso8601String(),
            'expires_at' => $e->expires_at?->utc()->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $data */
    public function audited(string $action, ?string $actorId, array $data): void
    {
        $workspaceId = $this->tenant->require();
        DB::afterCommit(fn () => $this->audit->workspace($workspaceId, $action, $actorId, null, $data));
    }

    /** @return Builder<Order> */
    private function query(OrderExport $export): Builder
    {
        if ($export->kind === 'board') {
            $stages = array_values(array_map('strval', (array) ($export->filters['stages'] ?? [])));

            return $this->boardFilters->apply(Order::query(), $export->filters)->whereIn('stage', $stages);
        }

        return $this->listFilters->apply(Order::query(), $export->filters);
    }

    /**
     * @param  resource  $out
     * @param  list<Order>  $orders
     */
    private function write($out, array $orders, bool $reveal, bool $profit): int
    {
        $ids = array_map(fn (Order $o): string => $o->id, $orders);
        $items = [];
        foreach (OrderItem::query()->whereIn('order_id', $ids)->orderBy('position')->get() as $i) {
            $items[(string) $i->order_id][] = $i->quantity.' × '.$i->title.($i->variant === null ? '' : ' ('.$i->variant.')');
        }
        $profits = $profit ? $this->profits->forOrders($ids) : [];

        foreach ($orders as $o) {
            $address = $o->deliveryAddress();
            $line = [
                $o->number, $o->placed_at->utc()->toIso8601String(), $o->status->value, $o->customer_name, PersonalDataMask::phone($o->customer_phone, $reveal),
                $address->governorate?->nameEn() ?? Places::nameOf($address->region), $address->line(), implode(', ', $items[$o->id] ?? []), $o->payment_method, $o->currency,
                ...array_map(fn (int $minor): float => self::decimal($minor, $o->currency), [$o->subtotal, $o->shipping, $o->discount, $o->total, $o->cod_amount]),
                $o->deposit_status, $o->deposit_paid === null ? null : self::decimal($o->deposit_paid, $o->currency), $o->risk_score,
                $o->source->value, $o->courier, $o->tracking_number, $o->delivery_status?->value, $o->confirmed_at?->utc()->toIso8601String(),
            ];
            if ($profit) {
                $p = $profits[$o->id] ?? null;
                // without any product cost there is no profit to give: the two cells stay empty, `net_profit_estimated` says true
                array_push($line, $p === null || ! $p['costed'] ? null : self::decimal($p['amount'], $p['currency']), $p !== null && $p['costed'] ? $p['currency'] : null, $p['estimated'] ?? null);
            }
            CsvWriter::row($out, $line);
        }

        return count($orders);
    }

    /** Money as a number in the currency's units: a loss stays a number (a text starting with - is quoted as a formula). */
    private static function decimal(int $minor, string $currency): float
    {
        $digits = Currency::minorDigits($currency);

        return round($minor / 10 ** $digits, $digits);
    }

    private static function path(OrderExport $export): string
    {
        return self::FOLDER."/{$export->workspace_id}/{$export->id}.csv";
    }

    /** @param Builder<OrderExport> $exports */
    private function remove(Builder $exports): int
    {
        $n = 0;
        foreach ($exports->get() as $export) {
            $export->forceFill(['status' => 'expired', 'path' => null, 'filters' => (object) []])->save();
            Storage::disk($export->disk)->delete(self::path($export)); // by its name: a build finishing meanwhile wrote it after the row was read
            $n++;
        }

        return $n;
    }

    private function notify(OrderExport $export): void
    {
        $user = Catalog::table('users')->where('id', $export->requested_by)->first(['email', 'name', 'locale']);
        if ($user === null || (string) $user->email === '') {
            return;
        }
        $name = (string) Catalog::table('workspaces')->where('id', $export->workspace_id)->value('name');
        $url = rtrim((string) config('app.frontend_url'), '/').'/orders?export='.$export->id;
        $notice = new OrderExportReady($name, $url, (string) $export->expires_at?->utc()->toIso8601String(), (int) $export->rows);
        $notice->askedAt = (string) $export->created_at?->utc()->toIso8601String();
        $notice->timezone = app(WorkspaceLocale::class)->timezone($export->workspace_id);
        Notification::route('mail', (string) $user->email)->notify($notice->to((string) $user->name, (string) $user->locale));
    }
}
