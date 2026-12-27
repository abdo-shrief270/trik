<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Queue\UniqueWhenQueued;
use App\Support\Tenancy\TenantContext;
use App\Support\Webhooks\WebhookAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Outbound\OutboundWebhooks;
use Modules\Commerce\Infrastructure\Models\WebhookDelivery;
use Modules\Commerce\Infrastructure\Models\WebhookEndpoint;
use Throwable;

/**
 * Sends a workspace's due outbound webhook deliveries (#121), oldest first. Each is claimed with SKIP LOCKED and a
 * 2-minute lease (committed before the call, so no transaction is held open over the network; a worker that dies
 * mid-call leaves it to the next run). One at a time per endpoint, so a receiver gets the events in the order they happened,
 * whatever the number of workers; one that failed comes again later, after newer ones. The body is signed as sent; the address is SSRF-checked again on every attempt
 * and pinned; redirects are not followed. A 2xx delivers it; anything else is retried after 1 min, 5 min, 30 min,
 * 2 h, 6 h and 12 h (commerce.outbound_webhooks.backoff), then failed (replay it from the log).
 *
 * An endpoint that is away doesn't hold up the others, as in Developer's DeliverWebhooks: it rests for a minute with everything
 * that waits for it, and a job takes no new delivery after RUN_SECONDS.
 */
final class DeliverStoreWebhooks implements ShouldBeUniqueUntilProcessing, ShouldQueue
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
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'commerce-outbound:'.$this->workspaceId.($this->delay === null ? '' : ':again');
    }

    public function handle(TenantContext $context, SafeUrl $safe): void
    {
        $context->run($this->workspaceId, function () use ($safe): void {
            $perRun = (int) config('commerce.outbound_webhooks.per_run', 100);
            $elsewhere = []; // endpoints another worker is sending to: it looks for more after each delivery, so they are its work
            $until = hrtime(true) + self::RUN_SECONDS * 1_000_000_000;
            for ($sent = 0; $sent < $perRun && hrtime(true) < $until;) {
                $endpoint = $this->due()->whereNotIn('endpoint_id', $elsewhere)->value('endpoint_id');
                if (! is_string($endpoint)) {
                    return;
                }
                $lock = Cache::lock('commerce-outbound:sending:'.$endpoint, self::LOCK_SECONDS);
                if (! $lock->get()) {
                    $elsewhere[] = $endpoint;

                    continue;
                }
                try {
                    $delivery = $this->claim($endpoint);
                    if ($delivery !== null) {
                        $this->deliver($delivery, $safe);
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

    private function claim(string $endpoint): ?WebhookDelivery
    {
        return DB::transaction(function () use ($endpoint): ?WebhookDelivery {
            /** @var WebhookDelivery|null $d */
            $d = $this->due()->where('endpoint_id', $endpoint)->lock('for update skip locked')->first();
            $d?->update(['next_attempt_at' => now()->addMinutes(2)]); // the lease

            return $d;
        });
    }

    private function deliver(WebhookDelivery $d, SafeUrl $safe): void
    {
        $endpoint = WebhookEndpoint::query()->find($d->endpoint_id);
        if ($endpoint === null || ! $endpoint->active) {
            $d->update(['status' => 'failed', 'error' => 'endpoint-disabled', 'next_attempt_at' => null]);

            return;
        }

        $body = json_encode($d->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timestamp = now()->getTimestamp();
        $started = hrtime(true);
        $status = null;
        $excerpt = null;
        $error = null;
        try {
            $secret = $endpoint->secret;
            $http = Http::withHeaders([
                'Trik-Webhook-Id' => $d->event_id,
                'Trik-Webhook-Timestamp' => (string) $timestamp,
                'Trik-Signature' => OutboundWebhooks::sign($secret, $timestamp, $body),
                'User-Agent' => 'Trik-Webhooks/1.0 (+https://trik.chat)',
            ])->withBody($body, 'application/json')->timeout((int) config('commerce.outbound_webhooks.timeout', 10))->connectTimeout(5);
            // only the status and a short excerpt are kept: the answer is read up to 1 MB, never more
            $limit = new ResponseLimit((int) config('commerce.outbound_webhooks.max_response_bytes', 1024 * 1024));
            $response = $limit->send($http, fn (PendingRequest $h): Response => $safe->send($h, 'POST', $endpoint->url));
            $status = $response->status();
            $excerpt = Str::limit(trim((string) preg_replace('/\s+/', ' ', strip_tags($response->body()))), 290);
            if ($response->redirect()) {
                $error = 'redirect-not-followed';
            } elseif (! $response->successful()) {
                $error = 'http-'.$status;
            }
        } catch (ResponseTooLarge $e) {
            // the status line was read before the transfer was stopped: a 2xx is a delivery, whatever the body
            $status = $e->status;
            $excerpt = '('.$e->getMessage().')';
            $error = match (true) {
                $status === null => 'response-too-large',
                $status >= 200 && $status < 300 => null,
                $status >= 300 && $status < 400 => 'redirect-not-followed',
                default => 'http-'.$status,
            };
        } catch (UnsafeUrl) {
            $error = 'unsafe-url';
        } catch (UnreadableSecret $e) {
            report($e);
            $error = 'secret-unreadable';
        } catch (ConnectionException $e) {
            $error = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connection-failed';
        } catch (Throwable $e) {
            report($e);
            $error = 'connection-failed';
        }
        $ms = (int) ((hrtime(true) - $started) / 1_000_000);

        if ($error === null) {
            $d->update(['status' => 'delivered', 'attempts' => $d->attempts + 1, 'response_status' => $status, 'response_excerpt' => $excerpt ?: null, 'error' => null, 'duration_ms' => $ms, 'delivered_at' => now(), 'next_attempt_at' => null]);
            $endpoint->update(['consecutive_failures' => 0, 'last_delivery_at' => now()]);

            return;
        }

        /** @var list<int> $backoff */
        $backoff = (array) config('commerce.outbound_webhooks.backoff', [60, 300, 1800, 7200, 21600, 43200]);
        $attempts = $d->attempts + 1;
        $final = $attempts > count($backoff) || in_array($error, ['unsafe-url', 'secret-unreadable'], true);
        $d->update([
            'status' => $final ? 'failed' : 'pending', 'attempts' => $attempts, 'response_status' => $status, 'response_excerpt' => $excerpt ?: null,
            'error' => $error, 'duration_ms' => $ms, 'next_attempt_at' => $final ? null : now()->addSeconds((int) $backoff[$attempts - 1]),
        ]);
        if ($final) {
            $endpoint->update(['consecutive_failures' => $endpoint->consecutive_failures + 1]);
        } else {
            self::again($d->workspace_id, (int) $backoff[$attempts - 1]);
        }
        if (WebhookAttempt::isAway($error)) {
            WebhookDelivery::query()->where('endpoint_id', $endpoint->id)->where('status', 'pending')->where('next_attempt_at', '<=', now())
                ->update(['next_attempt_at' => now()->addSeconds(self::REST_SECONDS)]);
        }
    }
}
