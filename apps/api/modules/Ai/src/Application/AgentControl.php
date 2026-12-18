<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Infrastructure\Models\AgentConversation;
use Modules\Inbox\Application\Channels;

/** A person takes a conversation from the agent, or gives it back (#262). Audited. */
final class AgentControl
{
    public function __construct(
        private readonly ConversationContext $context,
        private readonly AiAudit $audit,
        private readonly Realtime $realtime,
        private readonly TenantContext $tenant,
    ) {}

    public function state(string $conversationId): AgentConversation
    {
        $customer = $this->context->customer($conversationId) ?? throw Problem::notFound();

        return AgentConversation::query()->find($conversationId) ?? new AgentConversation([
            'conversation_id' => $conversationId, 'contact_id' => $customer['contact_id'], 'contact_phone' => $customer['phone'], 'state' => 'active', 'changed_at' => now(),
        ]);
    }

    /** @param 'paused'|'active' $state */
    public function set(string $conversationId, string $state, string $userId): AgentConversation
    {
        $conversation = $this->state($conversationId);

        return DB::transaction(function () use ($conversation, $state, $userId): AgentConversation {
            $conversation->fill([
                'state' => $state, 'reason' => $state === 'paused' ? 'paused_by_person' : 'resumed_by_person',
                'paused_by' => $state === 'paused' ? $userId : null, 'changed_at' => now(),
                // a resumed conversation starts its turn count again
                'turns' => $state === 'active' ? 0 : $conversation->turns,
            ])->save();
            $this->audit->record('person', $state === 'paused' ? 'agent.pause' : 'agent.resume', 'ok', null, [], [], null, $conversation->conversation_id, $userId);
            $ws = $this->tenant->require();
            $payload = ['type' => $state === 'paused' ? 'ai.paused' : 'ai.resumed', 'conversation_id' => $conversation->conversation_id, 'reason' => $conversation->reason];
            DB::afterCommit(fn () => $this->realtime->publish([['channel' => Channels::inbox($ws), 'data' => $payload]]));

            return $conversation;
        });
    }
}
