<?php

declare(strict_types=1);

namespace Modules\Developer\Application\Jobs;

use App\Support\Tenancy\TenantContext;
use App\Support\Webhooks\WebhookSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Developer\Application\DisabledWebhookNotifier;
use Modules\Developer\Application\Webhooks;
use Modules\Developer\Infrastructure\Models\WebhookDelivery;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;

/**
 * Sends a workspace's due webhook deliveries (#285), oldest first. Each is claimed with SKIP LOCKED and a 2-minute
 * lease (committed before the call: no transaction is held open over the network; a worker that dies mid-call leaves
 * it to the next run). WebhookSender signs, SSRF-checks, pins, caps the answer and never follows redirects. A 2xx
 * delivers it; anything else is retried after 1 min, 5 min, 30 min, 2 h, 6 h and 12 h, then failed (replay it from the
 * log). Every failed attempt extends the subscription's streak; once it has failed `disable_after_failures` times in a
 * row and for `disable_after_hours` without a success, it is switched off and the owners emailed.
 */
final class DeliverWebhooks implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public function __construct(public readonly string $workspaceId)
    {
        $this->onQueue((string) config('developer.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'developer-webhooks:'.$this->workspaceId;
    }

    public function handle(TenantContext $context, WebhookSender $sender, Webhooks $webhooks, DisabledWebhookNotifier $notifier): void
    {
        $context->run($this->workspaceId, function () use ($sender, $webhooks, $notifier): void {
            $perRun = (int) config('developer.webhooks.per_run', 100);
            for ($sent = 0; $sent < $perRun; $sent++) {
                $delivery = DB::transaction(function (): ?WebhookDelivery {
                    /** @var WebhookDelivery|null $d */
                    $d = WebhookDelivery::query()->where('status', 'pending')->where('next_attempt_at', '<=', now())
                        ->orderBy('next_attempt_at')->lock('for update skip locked')->first();
                    $d?->update(['next_attempt_at' => now()->addMinutes(2)]); // the lease

                    return $d;
                });
                if ($delivery === null) {
                    return;
                }
                $this->deliver($delivery, $sender, $webhooks, $notifier);
            }
            self::dispatch($this->workspaceId); // more waiting: continue in a fresh job
        });
    }

    private function deliver(WebhookDelivery $d, WebhookSender $sender, Webhooks $webhooks, DisabledWebhookNotifier $notifier): void
    {
        $sub = WebhookSubscription::query()->find($d->subscription_id);
        if ($sub === null || ! $sub->active) {
            $d->update(['status' => 'failed', 'error' => 'subscription-disabled', 'next_attempt_at' => null]);

            return;
        }

        $body = json_encode($d->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $attempt = $sender->send($sub->url, fn (): string => $sub->secret, $d->event_id, $body,
            (int) config('developer.webhooks.timeout', 10), (int) config('developer.webhooks.max_response_bytes', 1048576));

        if ($attempt->delivered()) {
            $d->update(['status' => 'delivered', 'attempts' => $d->attempts + 1, 'response_status' => $attempt->status, 'response_excerpt' => $attempt->excerpt,
                'error' => null, 'duration_ms' => $attempt->durationMs, 'delivered_at' => now(), 'next_attempt_at' => null]);
            $sub->update(['consecutive_failures' => 0, 'failing_since' => null, 'last_delivery_at' => now()]);

            return;
        }

        /** @var list<int> $backoff */
        $backoff = (array) config('developer.webhooks.backoff', [60, 300, 1800, 7200, 21600, 43200]);
        $attempts = $d->attempts + 1;
        $final = $attempts > count($backoff) || $attempt->permanent();
        $d->update([
            'status' => $final ? 'failed' : 'pending', 'attempts' => $attempts, 'response_status' => $attempt->status, 'response_excerpt' => $attempt->excerpt,
            'error' => $attempt->error, 'duration_ms' => $attempt->durationMs, 'next_attempt_at' => $final ? null : now()->addSeconds((int) $backoff[$attempts - 1]),
        ]);
        $sub->update(['consecutive_failures' => $sub->consecutive_failures + 1, 'failing_since' => $sub->failing_since ?? now()]);
        Log::info('developer.webhook_failed', ['subscription' => $sub->id, 'delivery' => $d->id, 'error' => $attempt->error, 'final' => $final]);

        if ($sub->consecutive_failures >= (int) config('developer.webhooks.disable_after_failures', 10)
            && $sub->failing_since !== null && $sub->failing_since->lte(now()->subHours((int) config('developer.webhooks.disable_after_hours', 72)))) {
            $webhooks->disable($sub, 'failing');
            $notifier->tell($sub, $attempt->status);
        }
    }
}
