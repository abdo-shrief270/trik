<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Events\EventPublisher;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Currency;
use Modules\Couriers\Application\Contracts\CourierCapability;
use Modules\Couriers\Application\Contracts\CourierRequestFailed;
use Modules\Couriers\Application\Contracts\SettlementLine;
use Modules\Couriers\Application\Contracts\SettlementReport;
use Modules\Couriers\Application\Contracts\UnsupportedByCourier;
use Modules\Couriers\Application\Events\SettlementImported;
use Modules\Couriers\Infrastructure\Models\Settlement;
use Modules\Workspaces\Application\AuditLog;

/**
 * Courier settlement reports (#202): what the courier collected on delivery, its fees and the day it paid the seller,
 * per shipment. Read from the courier's API (Settlements capability) or imported from its sheet (CSV). Each report is
 * kept once per (courier, reference): importing it again changes nothing. Lines are matched to the workspace's
 * shipments by tracking number; the rest are listed as unmatched. The settlement delay feeds the scorecard (#203).
 */
final class Settlements
{
    public const MAX_LINES = 5000;

    /** Header names a courier's sheet may use, per field. */
    private const COLUMNS = [
        'tracking_number' => ['tracking_number', 'tracking number', 'tracking', 'awb', 'waybill', 'shipment', 'رقم الشحنة', 'رقم التتبع'],
        'cod_collected' => ['cod_collected', 'cod collected', 'cod', 'collected', 'cod amount', 'المحصل', 'مبلغ التحصيل'],
        'fees' => ['fees', 'fee', 'shipping fees', 'shipping fee', 'المصاريف', 'مصاريف الشحن'],
        'settled_on' => ['settled_on', 'settled on', 'settlement date', 'date', 'تاريخ التسوية'],
    ];

    public function __construct(
        private readonly CourierAccounts $accounts,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly EventPublisher $events,
    ) {}

    /**
     * Imports a courier's settlement sheet. Amounts in the currency's main unit ("1,250.50"). 422 `invalid-settlement`
     * with the first problem row.
     *
     * @return array{0: Settlement, 1: bool} the settlement, and whether it was imported now
     */
    public function importCsv(UploadedFile $file, string $accountId, ?string $reference, string $currency, ?string $actorId): array
    {
        $account = $this->accounts->find($accountId);
        $content = (string) file_get_contents((string) $file->getRealPath());
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (! mb_check_encoding($content, 'UTF-8')) {
            throw Problem::unprocessable('invalid-settlement', 'The file must be a UTF-8 CSV.');
        }
        $rows = array_values(array_filter(array_map(fn (string $line): array => str_getcsv($line, escape: ''), preg_split('/\r\n|\n|\r/', $content) ?: []),
            fn (array $r): bool => array_filter($r, fn (?string $c): bool => trim((string) $c) !== '') !== []));
        if (count($rows) < 2) {
            throw Problem::unprocessable('invalid-settlement', 'The file has no lines.');
        }
        if (count($rows) - 1 > self::MAX_LINES) {
            throw Problem::unprocessable('invalid-settlement', 'At most '.self::MAX_LINES.' lines a file.');
        }
        $header = array_map(fn (?string $h): string => mb_strtolower(trim((string) $h)), $rows[0]);
        $index = [];
        foreach (self::COLUMNS as $field => $names) {
            foreach ($header as $i => $h) {
                if (in_array($h, $names, true)) {
                    $index[$field] = $i;
                    break;
                }
            }
        }
        if (! isset($index['tracking_number'], $index['cod_collected'])) {
            throw Problem::unprocessable('invalid-settlement', 'The file needs a tracking_number and a cod_collected column.');
        }

        $digits = Currency::minorDigits($currency);
        $lines = [];
        $reportDay = null;
        foreach (array_slice($rows, 1) as $n => $row) {
            $tracking = trim((string) ($row[$index['tracking_number']] ?? ''));
            $cod = self::money((string) ($row[$index['cod_collected']] ?? ''), $digits);
            $fees = isset($index['fees']) ? self::money((string) ($row[$index['fees']] ?? '0'), $digits) : 0;
            $day = isset($index['settled_on']) ? self::day((string) ($row[$index['settled_on']] ?? '')) : null;
            if ($tracking === '' || strlen($tracking) > 64 || $cod === null || $fees === null) {
                throw Problem::unprocessable('invalid-settlement', 'Line '.($n + 2).' needs a tracking number and amounts like 1250.50.', ['line' => $n + 2]);
            }
            $lines[] = new SettlementLine($tracking, $cod, $fees, $day);
            $reportDay = $day !== null && ($reportDay === null || $day > $reportDay) ? $day : $reportDay;
        }
        $reference ??= 'csv-'.substr(hash('sha256', $content), 0, 24);

        return $this->apply($account->provider, $account->id, new SettlementReport($reference, $reportDay, strtoupper($currency), $lines), 'csv', $actorId);
    }

    /**
     * Reads the settlements of a period from the courier (Settlements capability). 409 `courier-unsupported`.
     *
     * @return array{imported: int, existing: int, settlements: list<Settlement>}
     */
    public function sync(string $accountId, DateTimeImmutable $from, DateTimeImmutable $to, ?string $actorId): array
    {
        [$provider, $account] = $this->accounts->resolve($accountId, null);
        if (! in_array(CourierCapability::Settlements, $provider->capabilities(), true)) {
            throw Problem::conflict('courier-unsupported', 'This courier gives no settlement reports through its API. Import its settlement sheet instead.');
        }
        try {
            $reports = $provider->settlements($account, $from, $to);
        } catch (UnsupportedByCourier) {
            throw Problem::conflict('courier-unsupported', 'This courier gives no settlement reports through its API. Import its settlement sheet instead.');
        } catch (CourierRequestFailed $e) {
            throw Problem::make(502, 'courier-unavailable', 'The courier did not answer: '.$e->getMessage());
        } catch (UnreadableSecret) {
            throw Problem::conflict('secret-unreadable', 'This courier account\'s credentials can\'t be read any more. Enter them again.');
        }
        $imported = 0;
        $out = [];
        foreach (array_slice($reports, 0, 100) as $report) {
            [$settlement, $created] = $this->apply($provider->key(), $accountId, $report, 'api', $actorId);
            $imported += $created ? 1 : 0;
            $out[] = $settlement;
        }

        return ['imported' => $imported, 'existing' => count($out) - $imported, 'settlements' => $out];
    }

    /** @return array{0: Settlement, 1: bool} */
    private function apply(string $provider, ?string $accountId, SettlementReport $report, string $source, ?string $actorId): array
    {
        $ws = $this->tenant->require();
        $reference = mb_substr($report->reference, 0, 128);
        $result = DB::transaction(function () use ($ws, $provider, $accountId, $report, $source, $actorId, $reference): array {
            $id = (string) Str::uuid7();
            $created = DB::table('couriers_settlements')->insertOrIgnore([
                'id' => $id, 'workspace_id' => $ws, 'account_id' => $accountId, 'provider' => $provider, 'reference' => $reference,
                'source' => $source, 'settled_on' => $report->settledOn?->format('Y-m-d'), 'currency' => $report->currency,
                'imported_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($created === 0) {
                return [Settlement::query()->where('provider', $provider)->where('reference', $reference)->firstOrFail(), false, []];
            }

            $matched = 0;
            $orderIds = [];
            $unmatched = [];
            $cod = 0;
            $fees = 0;
            foreach (array_chunk($report->lines, 500) as $chunk) {
                $values = [];
                $bindings = [];
                foreach ($chunk as $line) {
                    $values[] = '(?, ?::bigint, ?::bigint, ?::date)';
                    array_push($bindings, $line->trackingNumber, $line->codCollected, $line->fees,
                        ($line->settledOn ?? $report->settledOn ?? new DateTimeImmutable)->format('Y-m-d'));
                    $cod += $line->codCollected;
                    $fees += $line->fees;
                }
                $updated = DB::select(
                    'update couriers_shipments s set cod_collected = v.cod, fees = v.fees, settled_at = v.day, settlement_id = ?, updated_at = now()
                     from (values '.implode(', ', $values).') as v(tracking, cod, fees, day)
                     where s.workspace_id = ? and s.provider = ? and s.tracking_number = v.tracking and s.booking_state = \'booked\'
                     returning s.tracking_number, s.order_id',
                    [$id, ...$bindings, $ws, $provider],
                );
                $found = array_map(fn (object $r): string => (string) (get_object_vars($r)['tracking_number'] ?? ''), $updated);
                foreach ($updated as $r) {
                    $orderIds[] = (string) (get_object_vars($r)['order_id'] ?? '');
                }
                $matched += count($found);
                foreach ($chunk as $line) {
                    if (! in_array($line->trackingNumber, $found, true) && count($unmatched) < 100) {
                        $unmatched[] = $line->trackingNumber;
                    }
                }
            }
            $settlement = Settlement::query()->findOrFail($id);
            $settlement->fill(['lines' => count($report->lines), 'matched' => $matched, 'unmatched' => $unmatched, 'cod_collected' => $cod, 'fees' => $fees])->save();

            return [$settlement, true, array_values(array_filter($orderIds))];
        });
        if ($result[1]) {
            $this->audit->workspace($ws, 'couriers.settlement_imported', $actorId, null, [
                'settlement_id' => $result[0]->id, 'provider' => $provider, 'source' => $source, 'lines' => $result[0]->lines, 'matched' => $result[0]->matched,
            ]);
            // the matched orders' profit (#220) now has the courier's real fees
            $this->events->publish(new SettlementImported($ws, $result[0]->id, $result[2]));
        }

        return [$result[0], $result[1]];
    }

    /** "1,250.50" → 125050 (minor units), without floats; null when it isn't an amount. */
    public static function money(string $text, int $digits = 2): ?int
    {
        $text = str_replace([',', ' ', "\u{00A0}"], '', trim($text));
        if ($text === '') {
            return 0;
        }
        if (preg_match('/^(-?)(\d{1,12})(?:\.(\d{1,'.$digits.'}))?$/', $text, $m) !== 1) {
            return null;
        }
        $minor = (int) $m[2] * 10 ** $digits + (int) str_pad($m[3] ?? '0', $digits, '0');

        return $m[1] === '-' ? -$minor : $minor;
    }

    private static function day(string $text): ?DateTimeImmutable
    {
        $text = trim($text);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d'] as $format) {
            $day = DateTimeImmutable::createFromFormat('!'.$format, $text);
            if ($day !== false && $day->format($format) === $text) {
                return $day;
            }
        }

        return null;
    }
}
