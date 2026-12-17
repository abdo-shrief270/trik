<?php

declare(strict_types=1);

namespace Modules\Automations\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Automations\Application\ScheduledTriggers;
use Modules\Automations\Infrastructure\Models\Automation;

/**
 * One automation's scheduled trigger (abandoned carts, customers without an order), queued by the minute tick inside
 * the workspace so the tick itself only reads ids. A big win-back day goes page by page: each page queues the next
 * (`$after`, the last customer of the page). Unique per automation and page: a tick that comes round while a page
 * is still queued adds nothing.
 */
final class RunScheduledTrigger implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $uniqueFor = 300;

    public function __construct(public readonly string $automationId, public readonly ?string $after = null) {}

    public function uniqueId(): string
    {
        return $this->automationId.':'.($this->after ?? '');
    }

    public function handle(ScheduledTriggers $triggers): void
    {
        $automation = Automation::query()->find($this->automationId);
        if ($automation === null) {
            return;
        }
        $next = $triggers->run($automation, $this->after);
        if ($next !== null) {
            self::dispatch($this->automationId, $next);
        }
    }
}
