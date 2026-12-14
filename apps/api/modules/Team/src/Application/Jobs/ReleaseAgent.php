<?php

declare(strict_types=1);

namespace Modules\Team\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Team\Application\Assigner;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Infrastructure\Models\Agent;
use Modules\Team\Infrastructure\Models\TeamSettings;

/**
 * An agent went offline and the workspace reassigns (#58, `reassign_offline`): their open conversations go back to
 * the queue and through the assignment again. Conversations a person assigned stay unless `reassign_manual`. Does
 * nothing if they came back online meanwhile.
 */
final class ReleaseAgent implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $userId) {}

    public function handle(ConversationRouting $conversations, Assigner $assigner): void
    {
        $settings = TeamSettings::current();
        $agent = Agent::query()->find($this->userId);
        if (! $settings->reassign_offline || ($agent !== null && $agent->status !== AgentStatus::Offline)) {
            return;
        }

        foreach ($conversations->release($this->userId, $settings->reassign_manual) as $id) {
            $assigner->assign($id, 'agent_offline', $settings);
        }
    }
}
