<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Ai\Application\Agent\Responder;
use Modules\Ai\Application\Agent\VoiceNotePending;
use Modules\Inbox\Application\Events\CustomerWrote;

/**
 * The agent's turn for one conversation's newest customer message, inside its workspace (QueueTenancy). A voice note
 * still downloading waits AI_AGENT_VOICE_WAIT_SECONDS and tries again, five times, then goes to a person. A failure is
 * retried; the answer's claim (one per inbound message) means a retry never answers twice.
 */
final class RespondToCustomer implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const int VOICE_ATTEMPTS = 5;

    public int $tries = 8;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public function __construct(public readonly CustomerWrote $wrote)
    {
        $this->onQueue((string) config('ai.queue', 'default'));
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
