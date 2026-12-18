<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Modules\Ai\Application\Agent\Responder;
use Modules\Ai\Application\Agent\VoiceNotePending;
use Modules\Inbox\Application\Events\CustomerWrote;

/**
 * The agent's turn for one conversation's newest customer message, inside its workspace (QueueTenancy). A voice note
 * still downloading waits AI_AGENT_VOICE_WAIT_SECONDS and tries again, five times, then goes to a person. A failure is
 * retried; the answer's claim (one per inbound message) means a retry never answers twice. One turn at a time per
 * conversation: a second message that arrives while the agent is still thinking waits for that turn (so two quick "yes"
 * never create two orders, and replies never cross). Retried for up to 15 minutes in all.
 */
final class RespondToCustomer implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int VOICE_ATTEMPTS = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public function __construct(public readonly CustomerWrote $wrote)
    {
        $this->onQueue((string) config('ai.queue', 'default'));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->wrote->conversationId))->releaseAfter(15)->expireAfter(600)];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function handle(Responder $responder): void
    {
        try {
            $responder->respond($this->wrote, voiceGiveUp: $this->attempts() >= self::VOICE_ATTEMPTS);
        } catch (VoiceNotePending) {
            $this->release((int) config('ai.agent.voice_wait_seconds', 20));
        }
    }
}
