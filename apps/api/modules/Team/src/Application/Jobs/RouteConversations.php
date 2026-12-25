<?php

declare(strict_types=1);

namespace Modules\Team\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Inbox\Application\Events\CustomerWrote;
use Modules\Team\Application\Assigner;
use Modules\Team\Application\AutoReplies;
use Modules\Team\Application\Branches;
use Modules\Team\Application\ResponseTargets;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Throwable;

/**
 * Routes the conversations customers just wrote in (one job per webhook batch, one more per new conversation; Listeners): the response
 * target's due time, the branch's team (#291) and the automatic assignment of new and reopened conversations, then the
 * welcome or away message.
 * Each step is idempotent (a due time is set once per wait, an assigned conversation is left alone, an automatic
 * message is keyed on the customer's message), so a retry repeats nothing; one conversation's failure doesn't hold up
 * the others.
 */
final class RouteConversations implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param list<CustomerWrote> $conversations */
    public function __construct(public readonly array $conversations) {}

    public function turn(): ?Turn
    {
        $only = count($this->conversations) === 1 ? $this->conversations[0] : null;

        return $only?->opened === null ? null : Turn::customer($only->phone, $only->messageId);
    }

    public function handle(ResponseTargets $targets, Assigner $assigner, AutoReplies $replies, Branches $branches): void
    {
        $settings = TeamSettings::current();
        $failed = null;

        foreach ($this->conversations as $wrote) {
            try {
                $targets->schedule($wrote->conversationId, $settings);
                if ($wrote->opened !== null) {
                    // its branch's team first (#291), so the team's rule assigns it
                    $branches->routeConversation($wrote->conversationId, $wrote->contactId);
                    $assigner->assign($wrote->conversationId, $wrote->opened, $settings);
                }
                $replies->handle($wrote, $settings);
            } catch (Throwable $e) {
                report($e);
                $failed = $e;
            }
        }

        if ($failed !== null) {
            throw $failed; // retried: the steps already done are skipped
        }
    }
}
