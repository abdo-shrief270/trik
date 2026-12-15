<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Analytics\Application\Digest;

/** One workspace's digest for one day (#226), in the workspace (QueueTenancy carries it). Safe to run twice. */
final class SendDigestJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly string $workspaceId, public readonly string $day) {}

    public function uniqueId(): string
    {
        return $this->workspaceId.':'.$this->day;
    }

    public function handle(Digest $digest): void
    {
        $digest->send($this->workspaceId, $this->day);
    }
}
