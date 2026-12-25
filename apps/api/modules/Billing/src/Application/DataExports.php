<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Support\Csv\SpreadsheetCell;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Billing\Application\Jobs\BuildDataExport;
use Modules\Billing\Domain\ExportStatus;
use Modules\Billing\Infrastructure\Models\DataExport;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Data export on exit (#153): the whole workspace as a zip of CSV files, built in the queue and kept for
 * `billing.exports.ttl_hours`; the requester is emailed a link to the billing page, where they download it signed in
 * (never a bearer link in an email). At most `billing.exports.per_day` a day. Files:
 *  - orders.csv, order_items.csv, contacts.csv, conversations.csv, campaigns.csv;
 *  - messages.csv: metadata only (direction, type, status, times, the contact's phone), never message bodies.
 * Reads the other modules' tables directly, set-based and in id order (messages by their time; chunks of 1,000), inside the workspace (RLS):
 * an export of everything has no better home than one reader that knows every table it needs.
 */
final class DataExports
{
    /** file => [table, columns] */
    public const array FILES = [
        'orders' => ['orders_orders', ['id', 'number', 'source', 'external_id', 'status', 'payment_method', 'currency', 'subtotal', 'shipping', 'discount', 'total', 'cod_amount', 'customer_name', 'customer_phone', 'address', 'courier', 'tracking_number', 'note', 'placed_at', 'confirmed_at', 'cancelled_at', 'shipped_at', 'delivered_at', 'returned_at', 'created_at']],
        'order_items' => ['orders_items', ['id', 'order_id', 'sku', 'title', 'variant', 'quantity', 'unit_price', 'total']],
        'contacts' => ['contacts_contacts', ['id', 'phone', 'name', 'email', 'language', 'attributes', 'blocked_at', 'blocked_reason', 'flag_reason', 'created_at']],
        'conversations' => ['inbox_conversations', ['id', 'contact_id', 'status', 'number_id', 'last_message_at', 'closed_at', 'created_at']],
        'messages' => ['whatsapp_messages', ['id', 'number_id', 'direction', 'contact_phone', 'type', 'status', 'sent_at', 'delivered_at', 'read_at', 'failed_at', 'received_at', 'created_at']],
        'campaigns' => ['campaigns_campaigns', ['id', 'name', 'template_name', 'template_language', 'status', 'audience_count', 'schedule_at', 'started_at', 'completed_at', 'cancelled_at', 'created_at']],
    ];

    public function __construct(private readonly TenantContext $tenant) {}

    /** @throws Problem 429 export-limit */
    public function request(string $userId): DataExport
    {
        $perDay = max(1, (int) config('billing.exports.per_day', 3));

        return DB::transaction(function () use ($userId, $perDay): DataExport {
            // one request at a time per workspace: the daily count can't be passed by two at once
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['billing-export:'.$this->tenant->require()]);
            if (DataExport::query()->where('created_at', '>=', now()->subDay())->count() >= $perDay) {
                throw Problem::make(429, 'export-limit', "At most {$perDay} exports a day.");
            }
            $export = DataExport::query()->create(['requested_by' => $userId, 'status' => ExportStatus::Queued, 'disk' => (string) config('billing.exports.disk', 'local')]);
            BuildDataExport::dispatch($export->id)->afterCommit();

            return $export;
        });
    }

    /** Builds the zip (the job). */
    public function build(string $exportId): ?DataExport
    {
        $export = DataExport::query()->find($exportId);
        if ($export === null || $export->status !== ExportStatus::Queued) {
            return $export;
        }
        $export->forceFill(['status' => ExportStatus::Running])->save();
        $workspaceId = $this->tenant->require();
        $tmp = tempnam(sys_get_temp_dir(), 'trik-export-');
        if ($tmp === false) {
            throw new RuntimeException('No temporary file.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot write the zip.');
            }
            $counts = array_fill_keys(array_keys(self::FILES), 0);
            $parts = [];
            foreach (self::FILES as $file => [$table, $columns]) {
                $csv = tempnam(sys_get_temp_dir(), 'trik-csv-');
                $out = $csv !== false ? fopen($csv, 'w') : false;
                if ($csv === false || $out === false) {
                    throw new RuntimeException('No temporary file.');
                }
                fputcsv($out, $columns, escape: '');
                DB::table($table)->where('workspace_id', $workspaceId)->select($columns)
                    // as the chats show them: one that WhatsApp delivered late has a late id and its own time
                    ->when($file === 'messages', fn (Builder $q) => $q->orderBy('created_at'))->orderBy('id')
                    ->chunk(1000, function ($rows) use ($out, $columns, &$counts, $file): void {
                        foreach ($rows as $row) {
                            fputcsv($out, array_map(fn (string $c): string => self::cell(((array) $row)[$c] ?? null), $columns), escape: '');
                            $counts[$file]++;
                        }
                    });
                fclose($out);
                $zip->addFile($csv, "{$file}.csv");
                $parts[] = $csv;
            }
            $zip->close();
            foreach ($parts as $part) {
                @unlink($part);
            }

            $path = "exports/{$workspaceId}/{$export->id}.zip";
            $stream = fopen($tmp, 'r');
            Storage::disk($export->disk)->put($path, $stream === false ? '' : $stream);
            $size = (int) filesize($tmp);
            $export->forceFill(['status' => ExportStatus::Ready, 'path' => $path, 'size' => $size, 'counts' => $counts, 'ready_at' => now(),
                'expires_at' => now()->addHours(max(1, (int) config('billing.exports.ttl_hours', 72)))])->save();
        } catch (Throwable $e) {
            $export->forceFill(['status' => ExportStatus::Failed, 'error' => mb_substr($e->getMessage(), 0, 255)])->save();
            throw $e;
        } finally {
            @unlink($tmp);
        }

        return $export;
    }

    /** Deletes the files of exports past their time. */
    public function expire(): int
    {
        $n = 0;
        foreach (DataExport::query()->where('status', ExportStatus::Ready)->where('expires_at', '<=', now())->limit(100)->get() as $export) {
            if ($export->path !== null) {
                Storage::disk($export->disk)->delete($export->path);
            }
            $export->forceFill(['status' => ExportStatus::Expired, 'path' => null])->save();
            $n++;
        }

        return $n;
    }

    /** @return array<string, mixed> */
    public function present(DataExport $e): array
    {
        return [
            'id' => $e->id,
            'status' => $e->status->value,
            'size' => $e->size,
            'counts' => $e->counts,
            'error' => $e->status === ExportStatus::Failed ? 'export-failed' : null,
            'created_at' => $e->created_at?->toIso8601String(),
            'ready_at' => $e->ready_at?->toIso8601String(),
            'expires_at' => $e->expires_at?->toIso8601String(),
        ];
    }

    /** A CSV cell: jsonb as JSON, times as ISO 8601; a leading = + - @ (also after spaces) is quoted so a spreadsheet never runs it. */
    private static function cell(mixed $value): string
    {
        $text = match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) (is_scalar($value) ? $value : json_encode($value)),
        };

        return SpreadsheetCell::safe($text);
    }
}
