<?php

declare(strict_types=1);

namespace Modules\Contacts\Application\Jobs;

use App\Support\Queue\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Contacts\Application\ContactImports;

/** Saves a big contact import (#55) in its workspace (QueueTenancy); the import records its own failure. */
final class ApplyContactImport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly string $importId)
    {
        $this->onQueue(LongQueue::name());
    }

    public function handle(ContactImports $imports): void
    {
        $imports->process($this->importId);
    }
}
