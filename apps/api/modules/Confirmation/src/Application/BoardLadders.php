<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Orders\ConfirmationLadders;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Confirmation\Domain\LadderStep;
use Modules\Confirmation\Domain\RunStatus;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;

/** Where the board's orders are on the ladder (#194, W3): one query for the page, over each order's run, call and SMS. */
final class BoardLadders implements ConfirmationLadders
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function forOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $ws = $this->tenant->require();
        $rows = DB::select(<<<'SQL'
            select o.id as order_id, r.status, r.outcome, coalesce(r.messages_sent, 0) as messages_sent, coalesce(r.reminders_sent, 0) as reminders_sent, r.next_action_at,
                   c.id is not null as call_open, c.reason as call_reason, c.due_at,
                   exists (select 1 from confirmation_attempts a where a.workspace_id = ?::uuid and a.order_id = o.id and a.channel = 'sms') as sms
              from unnest(?::uuid[]) as o (id)
              left join confirmation_runs r on r.order_id = o.id and r.workspace_id = ?::uuid
              left join confirmation_calls c on c.order_id = o.id and c.workspace_id = ?::uuid and c.status <> 'done'
             where r.id is not null or c.id is not null
            SQL, [$ws, '{'.implode(',', $orderIds).'}', $ws, $ws]);

        $max = $rows === [] ? 0 : (int) ConfirmationSettings::current()->max_reminders;
        $out = [];
        foreach ($rows as $row) {
            $r = get_object_vars($row);
            $status = RunStatus::tryFrom((string) $r['status']);
            $call = (bool) $r['call_open'];
            $next = $call ? $r['due_at'] : $r['next_action_at'];
            $out[(string) $r['order_id']] = [
                'step' => LadderStep::of($status, (string) $r['outcome'], $call, (bool) $r['sms'], (int) $r['reminders_sent'])->value,
                'status' => $status === null ? 'none' : $status->value,
                'reason' => $call ? (string) $r['call_reason'] : ($r['outcome'] === null ? null : (string) $r['outcome']),
                'messages_sent' => (int) $r['messages_sent'],
                'reminders_sent' => (int) $r['reminders_sent'],
                'max_reminders' => $max,
                // when Trik (or the agent, for a call) acts next
                'next_at' => $next === null ? null : Carbon::parse((string) $next)->utc()->toIso8601String(),
            ];
        }

        return $out;
    }
}
