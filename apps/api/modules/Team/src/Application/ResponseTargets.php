<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Domain\BusinessCalendar;
use Modules\Team\Infrastructure\Models\TeamSettings;

/**
 * Response-time targets (#231): when a customer starts waiting, the wait gets a due time — the first-response target
 * until a person has ever answered this customer, the next-response target after — counted in business hours unless
 * the workspace says otherwise. `team:tick` marks the waits that pass it (`conversation.response_overdue`).
 */
final class ResponseTargets
{
    public function __construct(private readonly ConversationRouting $conversations, private readonly WorkingHours $hours, private readonly TenantContext $tenant) {}

    /** @return bool whether a due time was set */
    public function schedule(string $conversationId, TeamSettings $settings): bool
    {
        $c = $this->conversations->find($conversationId);
        if ($c === null || $c['status'] !== 'open' || $c['awaiting_since'] === null || $c['response_due_at'] !== null) {
            return false;
        }
        $minutes = $c['first_reply_at'] === null ? $settings->first_response_minutes : $settings->next_response_minutes;
        if ($minutes === null) {
            return false;
        }
        $calendar = $settings->response_business_hours ? $this->hours->calendar($settings) : BusinessCalendar::alwaysOpen($this->hours->zone());
        $due = $calendar->addOpenMinutes($c['awaiting_since'], $minutes);

        return $due !== null && $this->conversations->setResponseDue($conversationId, $c['awaiting_since'], $due);
    }

    /**
     * Keeps the waits that passed their target, for reports (the conversation itself only holds the current wait).
     *
     * @param  list<array{id: string, due_at: string}>  $breaches
     */
    public function recordBreaches(array $breaches): int
    {
        if ($breaches !== []) {
            DB::table('team_response_breaches')->insert(array_map(fn (array $b): array => [
                'id' => (string) Str::uuid7(), 'workspace_id' => $this->tenant->require(), 'conversation_id' => $b['id'], 'due_at' => $b['due_at'], 'created_at' => now(),
            ], $breaches));
        }

        return count($breaches);
    }

    /** Waits that passed their target in a period. */
    public function breaches(DateTimeInterface $from, DateTimeInterface $to): int
    {
        return DB::table('team_response_breaches')->whereBetween('created_at', [Carbon::instance($from)->utc(), Carbon::instance($to)->utc()])->count();
    }

    /**
     * Waits that passed their target in a period, per the conversation's assignee now (#143).
     *
     * @return array<string, int> user id => breaches
     */
    public function breachesByAssignee(DateTimeInterface $from, DateTimeInterface $to): array
    {
        $out = [];
        foreach (DB::select(
            'select c.assignee_id, count(*) as n from team_response_breaches b join inbox_conversations c on c.id = b.conversation_id'
            .' where b.created_at >= ?::timestamptz and b.created_at < ?::timestamptz and c.assignee_id is not null group by c.assignee_id',
            [Carbon::instance($from)->utc()->toIso8601String(), Carbon::instance($to)->utc()->toIso8601String()],
        ) as $r) {
            $out[(string) $r->assignee_id] = (int) $r->n;
        }

        return $out;
    }
}
