<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Features\Features;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Application\Jobs\RespondToCustomer;
use Modules\Ai\Infrastructure\Models\AiSettings;
use Modules\Inbox\Application\Channels;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Domain\Direction;

/** Wires the agent to the inbox. */
final class Listeners
{
    public function __construct(private readonly Realtime $realtime) {}

    /**
     * After a batch of customer messages is committed (inside the workspace): one agent turn per conversation, only when
     * the `ai_agent` feature and the agent are on (a cached feature read and one primary-key read otherwise).
     */
    public function customersWrote(CustomersWrote $event): void
    {
        if (! Features::enabled('ai_agent', $event->workspaceId) || ! (bool) AiSettings::query()->value('agent_enabled')) {
            return;
        }
        foreach ($event->conversations as $wrote) {
            if ($wrote->numberId !== null) {
                RespondToCustomer::dispatch($wrote);
            }
        }
    }

    /**
     * A person replied to a customer (#262): the agent stops answering that conversation at once. Synchronous, inside the
     * transaction that logged the message (MessagesLogged's in-transaction listener rules): one statement, and only when
     * the batch has a message a person sent. Automatic messages (the agent's own, welcome/away) never pause it.
     */
    public function messagesLogged(MessagesLogged $event): void
    {
        $phones = [];
        $by = null;
        foreach ($event->messages as $m) {
            if ($m->direction === Direction::Outbound && $m->sentBy !== null && ! $m->automatic) {
                $phones[] = $m->contactPhone;
                $by = $m->sentBy;
            }
        }
        if ($phones === []) {
            return;
        }
        $paused = DB::select(<<<'SQL'
            update ai_conversations set state = 'paused', reason = 'person_replied', paused_by = ?, changed_at = now()
            where workspace_id = ? and contact_phone = any(?::varchar[]) and state = 'active'
            returning conversation_id
            SQL, [$by, $event->workspaceId, '{'.implode(',', array_map(fn (string $p): string => '"'.addcslashes($p, '"\\').'"', array_unique($phones))).'}']);
        if ($paused === []) {
            return;
        }
        $ws = $event->workspaceId;
        $messages = array_values(array_map(fn (\stdClass $r): array => ['channel' => Channels::inbox($ws), 'data' => ['type' => 'ai.paused', 'conversation_id' => (string) $r->conversation_id, 'reason' => 'person_replied']], $paused));
        DB::afterCommit(fn () => $this->realtime->publish($messages));
    }
}
