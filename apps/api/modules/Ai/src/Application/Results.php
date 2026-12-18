<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the agent achieved between two days (#265): conversations it handled, the share it resolved without a person,
 * hand-offs and why, orders it created or changed, reviews and corrections, what it cost, and the agent time it saved
 * (replies × AI_AGENT_MINUTES_SAVED_PER_REPLY, an estimate). From ai_answers and ai_actions (indexed by workspace and time).
 */
final class Results
{
    /** @return array<string, mixed> */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->startOfDay()->utc(), $to->endOfDay()->utc()];
        $a = DB::table('ai_answers')->whereBetween('created_at', $range)->selectRaw(<<<'SQL'
            count(distinct conversation_id) filter (where outcome in ('replied', 'handed_off')) as conversations,
            count(distinct conversation_id) filter (where outcome = 'handed_off') as handed_off_conversations,
            count(*) filter (where outcome = 'replied') as replies,
            count(*) filter (where outcome = 'handed_off') as handoffs,
            count(*) filter (where review_status = 'approved') as approved,
            count(*) filter (where review_status = 'corrected') as corrected,
            count(*) filter (where review_status = 'rejected') as rejected,
            count(*) filter (where rating = 1) as rated_up,
            count(*) filter (where rating = -1) as rated_down,
            coalesce(sum(cost_micros), 0) as cost_micros
            SQL)->first();
        $reasons = DB::table('ai_answers')->whereBetween('created_at', $range)->where('outcome', 'handed_off')
            ->groupBy('reason')->orderByDesc(DB::raw('count(*)'))->selectRaw('reason, count(*) as n')->get()
            ->map(fn (\stdClass $r): array => ['reason' => (string) $r->reason, 'count' => (int) $r->n])->all();
        $actions = DB::table('ai_actions')->whereBetween('created_at', $range)->where('actor', 'agent')->where('status', 'ok')
            ->whereIn('action', ['create_order', 'confirm_order', 'cancel_order', 'edit_order'])
            ->groupBy('action')->selectRaw('action, count(*) as n')->pluck('n', 'action')->all();

        $conversations = (int) ($a->conversations ?? 0);
        $resolved = max(0, $conversations - (int) ($a->handed_off_conversations ?? 0));
        $replies = (int) ($a->replies ?? 0);

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'conversations' => $conversations,
            'resolved' => $resolved,
            'resolution_rate' => $conversations === 0 ? null : round($resolved / $conversations, 4),
            'replies' => $replies,
            'handoffs' => (int) ($a->handoffs ?? 0),
            'handoff_reasons' => array_values($reasons),
            'orders_created' => (int) ($actions['create_order'] ?? 0),
            'orders_confirmed' => (int) ($actions['confirm_order'] ?? 0),
            'orders_cancelled' => (int) ($actions['cancel_order'] ?? 0),
            'orders_edited' => (int) ($actions['edit_order'] ?? 0),
            'reviews' => ['approved' => (int) ($a->approved ?? 0), 'corrected' => (int) ($a->corrected ?? 0), 'rejected' => (int) ($a->rejected ?? 0),
                'rated_up' => (int) ($a->rated_up ?? 0), 'rated_down' => (int) ($a->rated_down ?? 0)],
            'cost_micros' => (int) ($a->cost_micros ?? 0),
            'minutes_saved' => round($replies * (float) config('ai.agent.minutes_saved_per_reply', 1.5), 1),
        ];
    }
}
