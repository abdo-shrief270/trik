<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\FailOnException;
use Modules\Couriers\Application\Rescues;

/** Sends a delivery rescue message (#196), now or when quiet hours end (couriers:tick). */
final class SendRescue implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $rescueId) {}

    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return $this->rescueId;
    }

    /** @return list<object> a credential no key reads fails the job once, never a retry loop */
    public function middleware(): array
    {
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(Rescues $rescues): void
    {
        $rescues->send($this->rescueId);
    }
}
