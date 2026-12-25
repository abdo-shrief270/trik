<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Console;

use App\Support\Events\Outbox\RedpandaProxy;
use App\Support\Features\Features;
use App\Support\Sharding\Catalog;
use Illuminate\Console\Command;
use Modules\WhatsApp\Application\Dispatcher\BroadcastHandover;

/**
 * How many workspaces' campaigns go to the Go dispatcher (ADR 0017), as a number: infra/production/go-services.sh asks before it stops
 * the dispatcher or puts back a release that doesn't know it. The switch itself is in Trik HQ › Features. System Lab workspaces have
 * every feature, but their numbers never leave Laravel: not counted.
 */
final class DispatcherCommand extends Command
{
    protected $signature = 'whatsapp:dispatcher';

    protected $description = "Print how many workspaces' campaigns the Go dispatcher sends";

    public function handle(): int
    {
        $on = 0;
        if (RedpandaProxy::configured()) {
            Catalog::table('workspaces')->where('sandbox', false)->orderBy('id')->select('id')->chunk(500, function ($rows) use (&$on): void {
                foreach ($rows as $row) {
                    $on += (int) Features::enabled(BroadcastHandover::FEATURE, (string) $row->id);
                }
            });
        }
        $this->line((string) $on);

        return self::SUCCESS;
    }
}
