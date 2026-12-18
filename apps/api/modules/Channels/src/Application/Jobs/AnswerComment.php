<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Channels\Application\CommentRules;

/**
 * A new comment's rules (#254), in its workspace (queued with it). Once: the comment's `rule_outcome` is set before
 * anything is sent, and a private message is claimed on the row, so a retry never answers twice.
 */
final class AnswerComment implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $commentId) {}

    public function handle(CommentRules $rules): void
    {
        $rules->answer($this->commentId);
    }
}
