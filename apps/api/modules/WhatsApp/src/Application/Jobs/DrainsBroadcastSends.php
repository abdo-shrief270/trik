<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Queue\CampaignQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\BroadcastCounters;
use Modules\WhatsApp\Application\Dispatcher\BroadcastHandover;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Application\Sending\BroadcastRun;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * The drain job (its sending is BroadcastRun), shared by DrainBroadcast and ResumeBroadcastDrain (a drain the stall wake queues,
 * unique per broadcast and slot). A run that carries on (its time is up, somebody waits) always queues a plain DrainBroadcast.
 *
 * @property-read string $numberId
 * @property-read string $broadcastId
 * @property-read TemplateMessage $template
 */
trait DrainsBroadcastSends
{
    /**
     * An unexpected error waits before the next try (never a hot loop for the 12 hours of retryUntil).
     *
     * @var list<int>
     */
    public array $backoff = [5, 30, 60];

    /** Broadcasts can take a while at the number's rate; keep retrying for up to 12 hours. */
    public function retryUntil(): Carbon
    {
        return now()->addHours(12);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // credentials no key can read (#362) don't get better with retries: fail now, once
        return [new FailOnException([UnreadableSecret::class])];
    }

    public function handle(ProviderRegistry $providers): void
    {
        $number = WhatsAppNumber::query()->find($this->numberId);

        // disconnected: its sends wait, unclaimed, until it is connected again (the campaigns tick wakes them) or the sweep
        // gives them up; asking the provider without credentials would only put them in doubt one by one
        if ($number === null || $number->status !== 'active') {
            return;
        }

        $this->drain($number, $providers);
    }

    private function drain(WhatsAppNumber $number, ProviderRegistry $providers): void
    {
        try {
            $adapter = $providers->for($number->toConnected());
        } catch (UnreadableSecret $e) {
            // nothing of this broadcast can be sent: say why on each send, then fail the job once (middleware)
            BroadcastCounters::moving($this->broadcastId, 'queued', 'failed', fn (): int => DB::update(
                "update whatsapp_broadcast_sends set status = 'failed', failed_at = now(), lease_until = null, updated_at = now(), error = ?::jsonb where broadcast_id = ? and status = 'queued'",
                [json_encode(['message' => 'The number\'s credentials can no longer be read: connect it again.', 'retryable' => false, 'http_status' => null, 'code' => 'credentials-unreadable']), $this->broadcastId],
            ));

            throw $e;
        } catch (ProviderRequestFailed $e) {
            // the workspace is suspended (#423): its sends wait, unclaimed. The campaigns tick skips suspended workspaces
            // and wakes the broadcast once it is reactivated; the sweep fails what is still queued after 13 hours.
            if ($e->retryable) {
                $this->release(60);
            }

            return;
        }

        if (BroadcastHandover::takes($number)) {
            $wait = app(BroadcastHandover::class)->run($number, $this->broadcastId, $this->template);
            if ($wait !== null && str_starts_with((string) $this->job?->getQueue(), CampaignQueue::PREFIX)) { // switched on meanwhile
                DrainBroadcast::dispatch($this->numberId, $this->broadcastId, $this->template)->onQueue(BroadcastHandover::queue(true, $this->broadcastId))->delay($wait);
            } elseif ($wait !== null) {
                $this->release($wait);
            }

            return;
        }
        if (BroadcastHandover::wasPlanned($this->broadcastId)) {
            app(SendBroadcast::class)->resume($this->numberId, $this->broadcastId, $this->template); // switched off meanwhile
        }

        $again = BroadcastRun::of($number, $adapter, $this->broadcastId, $this->template, max(0.0, (float) config('whatsapp.broadcast_run_seconds', DrainBroadcast::RUN_SECONDS)))->run();
        if ($again === 0) {
            DrainBroadcast::dispatch($this->numberId, $this->broadcastId, $this->template); // a fresh job: the rest waits in the campaign's queue
        } elseif ($again !== null) {
            $this->release($again);
        }
    }
}
