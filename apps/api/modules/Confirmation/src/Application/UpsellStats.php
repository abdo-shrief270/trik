<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use Illuminate\Support\Facades\DB;

/**
 * Upsell results for reports (#188, read by #560's analytics): offers sent between two moments, how many customers
 * added the item, declined or never answered, and the value added (piastres, per currency). Active workspace only.
 */
final class UpsellStats
{
    /** @return array{offered: int, accepted: int, declined: int, failed: int, unanswered: int, added: array<string, int>, not_in_store: int} */
    public function between(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $row = DB::selectOne(
            "select count(*) as offered, count(*) filter (where status = 'accepted') as accepted, count(*) filter (where status = 'declined') as declined,"
            ." count(*) filter (where status = 'failed') as failed, count(*) filter (where status = 'offered') as unanswered,"
            ." count(*) filter (where status = 'accepted' and store_synced = false) as not_in_store"
            .' from confirmation_upsells where offered_at >= ? and offered_at < ?',
            [$from, $to],
        );
        $added = [];
        foreach (DB::select("select currency, sum(price) as total from confirmation_upsells where status = 'accepted' and offered_at >= ? and offered_at < ? group by currency", [$from, $to]) as $r) {
            $added[(string) $r->currency] = (int) $r->total;
        }

        return [
            'offered' => (int) ($row->offered ?? 0), 'accepted' => (int) ($row->accepted ?? 0), 'declined' => (int) ($row->declined ?? 0),
            'failed' => (int) ($row->failed ?? 0), 'unanswered' => (int) ($row->unanswered ?? 0), 'added' => $added,
            'not_in_store' => (int) ($row->not_in_store ?? 0),
        ];
    }
}
