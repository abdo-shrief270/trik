<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Why a broadcast's failed sends failed (W32), grouped by cause: one grouped query on `whatsapp_broadcast_sends_queue_idx`
 * (broadcast, status), the monthly partitions pruned by the broadcast's start. The error is either Trik's own
 * (`{code, message}`) or the provider's (`{provider_errors: [{code, ...}]}`, from the status webhook); its first code
 * decides the cause. Codes are Meta's (Cloud API error codes) or Trik's own; unknown ones count as `other`.
 */
final class BroadcastFailures
{
    /** cause => codes. Meta: https://developers.facebook.com/docs/whatsapp/cloud-api/support/error-codes */
    public const array CAUSES = [
        'not_on_whatsapp' => ['131026'],
        'marketing_limit' => ['131049'],
        'opted_out' => ['131050'],
        'window_closed' => ['131047'],
        'rate_limit' => ['130429', '131048', '131056', '80007'],
        'template' => ['132000', '132001', '132005', '132007', '132012', '132015', '132016', '132068', '132069'],
        'media' => ['131051', '131052', '131053'],
        'account' => ['131031', '131042', '368', '190', 'credentials-unreadable'],
        'blocked' => ['contact-blocked'],
        'not_sent' => ['dispatch-lost'],
        'may_have_arrived' => ['send-outcome-unknown'],
    ];

    /**
     * @return list<array{cause: string, count: int, codes: list<array{code: string, count: int}>}> biggest cause first
     */
    public function of(string $broadcastId, DateTimeInterface $since): array
    {
        $rows = DB::select(
            "select coalesce(error->>'code', error->'provider_errors'->0->>'code', 'unknown') as code, count(*) as n from whatsapp_broadcast_sends"
            ." where broadcast_id = ? and status = 'failed' and created_at >= ? group by 1",
            [$broadcastId, $since],
        );
        $byCode = [];
        foreach (self::CAUSES as $cause => $codes) {
            foreach ($codes as $code) {
                $byCode[$code] = $cause;
            }
        }
        /** @var array<string, array{cause: string, count: int, codes: list<array{code: string, count: int}>}> $causes */
        $causes = [];
        foreach ($rows as $r) {
            $code = mb_substr((string) $r->code, 0, 48);
            $cause = $byCode[$code] ?? 'other';
            $causes[$cause] ??= ['cause' => $cause, 'count' => 0, 'codes' => []];
            $causes[$cause]['count'] += (int) $r->n;
            $causes[$cause]['codes'][] = ['code' => $code, 'count' => (int) $r->n];
        }
        foreach ($causes as &$c) {
            usort($c['codes'], fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        }
        unset($c);
        $list = array_values($causes);
        usort($list, fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['cause'], $b['cause']));

        return $list;
    }
}
