<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Sending;

use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\WorkerStopReason;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Throwable;

/**
 * Writes down the answers to calls whose run is over: it made way for a customer's message while they were on their way (BroadcastRun).
 * Between two jobs, whatever they are, and before the worker ends. Each in its own workspace. It never throws: the worker's other
 * jobs don't depend on it.
 *
 * @phpstan-import-type Outcome from BroadcastSends
 */
final class SettleOpenCalls
{
    /** What a worker that ends waits for the last answers: a little longer than a call may take. */
    private const float LAST_SECONDS = 17.0;

    public function __construct(private readonly OpenCalls $calls, private readonly BroadcastSends $sends, private readonly TenantContext $tenant) {}

    public static function register(Dispatcher $events): void
    {
        $events->listen(Looping::class, static function (): void {
            app(self::class)->settle();
        });
        $events->listen(WorkerStopping::class, static function (WorkerStopping $e): void {
            if ($e->reason !== WorkerStopReason::TimedOut) { // that one is said from a signal, in the middle of anything
                app(self::class)->settle(self::LAST_SECONDS);
            }
        });
    }

    /**
     * @param  float  $seconds  how long to wait for answers; 0: what is there
     * @param  string|null  $except  the campaign whose run is asking: it writes its own
     */
    public function settle(float $seconds = 0.0, ?string $except = null): void
    {
        $until = hrtime(true) / 1e9 + $seconds;
        while (! $this->calls->none()) {
            $this->calls->tick($seconds);
            $campaigns = [];
            foreach ($this->calls->take(except: $except) as $call) {
                $campaigns[$call->campaign->broadcastId][] = $call;
            }
            foreach ($campaigns as $calls) {
                try {
                    $outcomes = null;
                    $this->sends->patiently(function () use ($calls, &$outcomes): void {
                        $this->tenant->run($calls[0]->campaign->workspaceId, function () use ($calls, &$outcomes): void {
                            $outcomes ??= array_map(Answers::read(...), $calls); // once: an answer counts once for its number
                            $this->write($calls[0]->campaign, $outcomes);
                        });
                    });
                } catch (Throwable $e) {
                    report($e); // in doubt: given up when their lease is over
                }
            }
            if (hrtime(true) / 1e9 >= $until) {
                return;
            }
        }
    }

    /** @param list<Outcome> $outcomes */
    private function write(CampaignRef $campaign, array $outcomes): void
    {
        $this->sends->finish($campaign->broadcastId, $outcomes);
        // its run may have been the campaign's last: somebody has to come back
        $waits = array_column(array_filter($outcomes, fn (array $o): bool => $o['result'] === 'retry'), 'wait');
        if ($waits !== []) {
            DrainBroadcast::dispatch($campaign->numberId, $campaign->broadcastId, $campaign->template)->delay(max($waits) + 1);
        }
    }
}
