<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Jobs;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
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
 * mid-call leaves it to the next run). The body is signed as sent; the address is SSRF-checked again on every attempt
 * and pinned; redirects are not followed. A 2xx delivers it; anything else is retried after 1 min, 5 min, 30 min,
 * 2 h, 6 h and 12 h (commerce.outbound_webhooks.backoff), then failed (replay it from the log).
 */
final class DeliverStoreWebhooks implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 120;

    public function __construct(public readonly string $workspaceId)
    {
        $this->onQueue((string) config('commerce.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'commerce-outbound:'.$this->workspaceId;
    }

    public function handle(TenantContext $context, SafeUrl $safe): void
    {
        $context->run($this->workspaceId, function () use ($safe): void {
            $perRun = (int) config('commerce.outbound_webhooks.per_run', 100);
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
                $this->deliver($delivery, $safe);
            }
            self::dispatch($this->workspaceId); // more waiting: continue in a fresh job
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
        }
    }
}
