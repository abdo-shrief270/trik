<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use Illuminate\Support\Facades\DB;

/**
 * Which customers are in the middle of a confirmation (Automations, WP21): a run waiting to send or for their answer
 * (pending, sent), for their address (awaiting_address) or for what to change (awaiting_change), or an open address
 * request from the inbox, or a run their reply escalated to the team in the last day. Their messages belong to the
 * confirmation: no automation answers them. One query for a batch.
 */
final class ActiveConfirmations
{
    /**
     * @param  list<string>  $phones  international digits
     * @return list<string> the phones among them with a confirmation in progress
     */
    public function phones(array $phones): array
    {
        $phones = array_values(array_unique($phones));
        if ($phones === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($phones), '?'));
        // `sent` on its phone index; the other open states (and a run a reply just escalated to the team, #194: the
        // person handling it answers) on the workspace/status index, bounded to two weeks
        $rows = DB::select(
            "select customer_phone as phone from confirmation_runs where status = 'sent' and customer_phone in ({$marks})"
            ." union select customer_phone from confirmation_runs where status in ('pending', 'awaiting_address', 'awaiting_change', 'escalated')"
            ." and created_at > ? and customer_phone in ({$marks}) and (status <> 'escalated' or updated_at > ?)"
            ." union select contact_phone from confirmation_address_requests where status = 'awaiting' and contact_phone in ({$marks})",
            [...$phones, now()->subDays(14), ...$phones, now()->subDay(), ...$phones],
        );

        $out = [];
        foreach ($rows as $r) {
            $out[] = (string) ($r->phone ?? '');
        }

        return array_values(array_unique($out));
    }
}
