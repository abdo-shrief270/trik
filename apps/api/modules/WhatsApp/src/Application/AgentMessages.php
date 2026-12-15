<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * What each person sent in a period (#143): messages written by them (`sent_by`, not automatic) and the customers they
 * went to. Inside the active workspace; one query on the month partitions of the period.
 */
final class AgentMessages
{
    /** @return array<string, array{customers: int, messages: int}> user id => counts */
    public function byAgent(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $out = [];
        foreach (DB::select(
            'select sent_by, count(*) as messages, count(distinct contact_phone) as customers from whatsapp_messages'
            ." where direction = 'out' and sent_by is not null and not automatic and created_at >= ?::timestamptz and created_at < ?::timestamptz group by sent_by",
            [$from->format(DATE_ATOM), $to->format(DATE_ATOM)],
        ) as $r) {
            $out[(string) $r->sent_by] = ['customers' => (int) $r->customers, 'messages' => (int) $r->messages];
        }

        return $out;
    }
}
