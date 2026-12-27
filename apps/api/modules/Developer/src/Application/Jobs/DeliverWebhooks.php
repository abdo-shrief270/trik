<?php

declare(strict_types=1);

namespace Modules\Developer\Application\Jobs;

use App\Support\Queue\UniqueWhenQueued;
use App\Support\Tenancy\TenantContext;
use App\Support\Webhooks\WebhookSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Developer\Application\DisabledWebhookNotifier;
use Modules\Developer\Application\Webhooks;
use Modules\Developer\Infrastructure\Models\WebhookDelivery;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;

/**
 * Sends a workspace's due webhook deliveries (#285), oldest first. Each is claimed with SKIP LOCKED and a 2-minute
 * lease (committed before the call: no transaction is held open over the network; a worker that dies mid-call leaves
 * it to the next run). One at a time per subscription, so a receiver gets the events in the order they happened, whatever
 * the number of workers; one that failed comes again later, after newer ones (`data` carries the time). WebhookSender signs, SSRF-checks, pins, caps the answer and never follows redirects. A 2xx
 * delivers it; anything else is retried after 1 min, 5 min, 30 min, 2 h, 6 h and 12 h, then failed (replay it from the
 * log).
 *
 * **One address that is away doesn't hold up the others.** Each call to it takes a worker for as long as it may (10 seconds). So
 * after one that got no answer, or "not now" (429, 502, 503, 504), it rests for a minute with everything that waits for it, which
 * keeps its order. A job takes no new delivery after RUN_SECONDS and leaves the rest to a fresh one. A job with a delay comes
 * back when the first retry is due; the sweep, every minute, is for the later ones and for what a killed worker left.
 *
 * Every failed attempt extends the subscription's streak; once it has failed `disable_after_failures` times in a
 * row and for `disable_after_hours` without a success, it is switched off and the owners emailed.
 */
final class DeliverWebhooks implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use UniqueWhenQueued;

    /** Longer than any job lives, so it only runs out by itself when its worker was killed. */
    private const int LOCK_SECONDS = 75;

    /** Takes no new delivery after this: workers stop a job after 60 seconds, and one call may take 10. */
    private const int RUN_SECONDS = 30;

    private const int REST_SECONDS = 60;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public function __construct(public readonly string $workspaceId)
    {
        $this->onQueue((string) config('developer.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'developer-webhooks:'.$this->workspaceId.($this->delay === null ? '' : ':again');
    }

    public function handle(TenantContext $context, WebhookSender $sender, Webhooks $webhooks, DisabledWebhookNotifier $notifier): void
    {
        $context->run($this->workspaceId, function () use ($sender, $webhooks, $notifier): void {
            $perRun = (int) config('developer.webhooks.per_run', 100);
            $elsewhere = []; // subscriptions another worker is sending to: it looks for more after each delivery, so they are its work
            $until = hrtime(true) + self::RUN_SECONDS * 1_000_000_000;
            for ($sent = 0; $sent < $perRun && hrtime(true) < $until;) {
                $subscription = $this->due()->whereNotIn('subscription_id', $elsewhere)->value('subscription_id');
                if (! is_string($subscription)) {
                    return;
                }
                $lock = Cache::lock('developer-webhooks:sending:'.$subscription, self::LOCK_SECONDS);
                if (! $lock->get()) {
                    $elsewhere[] = $subscription;

                    continue;
                }
                try {
                    $delivery = $this->claim($subscription);
                    if ($delivery !== null) {
                        $this->deliver($delivery, $sender, $webhooks, $notifier);
                    }
                } finally {
                    $lock->release();
                }
                $sent++;
            }
            self::dispatch($this->workspaceId); // more waiting: continue in a fresh job
        });
    }

    /** A look when this retry is due. The delay alone tells the two apart, so that the release before knows the job. */
    private static function again(string $workspaceId, int $seconds): void
    {
        if ($seconds > self::REST_SECONDS || self::queueRunsInline(null)) {
            return; // longer waits: the sweep, to the minute
        }
        $look = new self($workspaceId);
        $look->uniqueFor = 2 * $seconds;
        dispatch($look->delay($seconds + 1));
    }

    /** @return Builder<WebhookDelivery> what is due, in the order it happened */
    private function due(): Builder
    {
        return WebhookDelivery::query()->where('status', 'pending')->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->orderBy('id');
    }

    private function claim(string $subscription): ?WebhookDelivery
    {
        return DB::transaction(function () use ($subscription): ?WebhookDelivery {
            /** @var WebhookDelivery|null $d */
            $d = $this->due()->where('subscription_id', $subscription)->lock('for update skip locked')->first();
            $d?->update(['next_attempt_at' => now()->addMinutes(2)]); // the lease

            return $d;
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
        if (! $final) {
            self::again($d->workspace_id, (int) $backoff[$attempts - 1]);
        }
        if ($attempt->away()) {
            WebhookDelivery::query()->where('subscription_id', $sub->id)->where('status', 'pending')->where('next_attempt_at', '<=', now())
                ->update(['next_attempt_at' => now()->addSeconds(self::REST_SECONDS)]);
        }
        Log::info('developer.webhook_failed', ['subscription' => $sub->id, 'delivery' => $d->id, 'error' => $attempt->error, 'final' => $final]);

        if ($sub->consecutive_failures >= (int) config('developer.webhooks.disable_after_failures', 10)
            && $sub->failing_since !== null && $sub->failing_since->lte(now()->subHours((int) config('developer.webhooks.disable_after_hours', 72)))) {
            $webhooks->disable($sub, 'failing');
            $notifier->tell($sub, $attempt->status);
        }
    }
}
