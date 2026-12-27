<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\TakeTurn;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Modules\Ai\Application\Agent\Responder;
use Modules\Ai\Application\Agent\VoiceNotePending;
use Modules\Inbox\Application\Events\CustomerWrote;
use Throwable;

/**
 * The agent's turn for one conversation's newest customer message, inside its workspace (QueueTenancy). A voice note
 * still downloading waits AI_AGENT_VOICE_WAIT_SECONDS and tries again, five times, then goes to a person. A failure is
 * retried; the answer's claim (one per inbound message) means a retry never answers twice. One turn at a time per
 * conversation: a second message that arrives while the agent is still thinking waits for that turn (so two quick "yes"
 * never create two orders, and replies never cross), in the line of everything that customer's messages set off (Turns). Retried for up to 15 minutes in all.
 *
 * A worker that is killed while the agent thinks: the job comes back after about a minute (RecoveringRedisQueue), finds its unfinished answer, and
 * hands the chat to a person. The same when the 15 minutes end without an answer (failed()).
 */
final class RespondToCustomer implements InOrder, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use WaitsItsTurn;

    public const int VOICE_ATTEMPTS = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    /** The workspace it was queued in (the queue carries it too; failed() may run after it is cleared). Not in the jobs of the release before. */
    public ?string $workspaceId = null;

    public function __construct(public readonly CustomerWrote $wrote)
    {
        $this->workspaceId = app(TenantContext::class)->id();
        $this->onQueue((string) config('ai.queue', 'default'));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // longer than a turn may take (60 s): only what a killed worker leaves runs out, and the customer waits for it
        return [new TakeTurn, (new WithoutOverlapping($this->wrote->conversationId))->releaseAfter(15)->expireAfter(75)];
    }

    public function turn(): ?Turn
    {
        return Turn::customer($this->wrote->phone ?? null, $this->wrote->messageId);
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

    public function failed(?Throwable $e): void
    {
        $give = fn (): string => app(Responder::class)->respond($this->wrote, giveUp: true);
        $this->workspaceId === null ? $give() : app(TenantContext::class)->run($this->workspaceId, $give);
    }
}
