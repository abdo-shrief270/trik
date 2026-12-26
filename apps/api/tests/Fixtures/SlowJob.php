<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Redis;

/** Writes in a list when it starts and ends; its first try takes $seconds (RecoveringRedisQueueTest). */
final class SlowJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public string $list, public int $seconds = 60, public ?int $timeout = null) {}

    public function handle(): void
    {
        $this->says('starts');
        if ($this->attempts() === 1) {
            for ($until = microtime(true) + $this->seconds; microtime(true) < $until; usleep(20_000));
        }
        $this->says('ends');
    }

    private function says(string $what): void
    {
        Redis::connection('default')->rpush($this->list, "{$this->attempts()} {$what}");
    }
}
