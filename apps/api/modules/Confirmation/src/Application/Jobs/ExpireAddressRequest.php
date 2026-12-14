<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Confirmation\Application\AddressCapture;

/** No reply to an address request in time: a person takes it (queued by confirmation:tick). */
final class ExpireAddressRequest implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $requestId) {}

    public function uniqueId(): string
    {
        return $this->requestId;
    }

    public function handle(AddressCapture $capture): void
    {
        $capture->expire($this->requestId);
    }
}
