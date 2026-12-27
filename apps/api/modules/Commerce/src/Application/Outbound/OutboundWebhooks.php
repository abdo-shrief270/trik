<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Outbound;

use App\Support\Http\Problem;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Webhooks\WebhookSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Jobs\DeliverStoreWebhooks;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\WebhookDelivery;
use Modules\Commerce\Infrastructure\Models\WebhookEndpoint;
use Modules\Workspaces\Application\AuditLog;

/**
 * Signed outbound webhooks for a store (#121): endpoints (https, public addresses only, at most 5 a store, the signing
 * secret shown once and stored encrypted), events queued as deliveries and sent by DeliverStoreWebhooks with retries,
 * a delivery log and replays. Call inside the workspace.
 *
 * Signature: `Trik-Signature: v1=<hex HMAC-SHA256(secret, "<Trik-Webhook-Timestamp>.<raw body>")>`; receivers refuse
 * timestamps older than 5 minutes (replays) and de-duplicate on `Trik-Webhook-Id` (the event id).
 */
final class OutboundWebhooks
{
    public const EVENTS = ['order.created', 'order.status_changed', 'order.address_fixed', 'order.delivery_changed', 'order.items_changed', 'order.payment_changed'];

    public function __construct(private readonly SafeUrl $safe, private readonly AuditLog $audit) {}

    /** The shared signature (App\Support\Webhooks\WebhookSignature): the developer webhooks (#285) sign the same way. */
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return WebhookSignature::sign($secret, $timestamp, $body);
    }

    /** @throws Problem 422 unsafe-url */
    public function checkUrl(string $url): void
    {
        try {
            $this->safe->check($url);
        } catch (UnsafeUrl $e) {
            throw Problem::unprocessable('unsafe-url', $e->getMessage(), ['reason' => $e->reason]);
        }
    }

    /**
     * @param  list<string>  $events
     * @return array{0: WebhookEndpoint, 1: string} the endpoint and its secret (shown once)
     */
    public function create(Store $store, string $url, array $events, ?string $actorId): array
    {
        $this->checkUrl($url);
        [$endpoint, $secret] = DB::transaction(function () use ($store, $url, $events, $actorId): array {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerce-endpoints:'.$store->id]);
            if (WebhookEndpoint::query()->where('store_id', $store->id)->count() >= (int) config('commerce.outbound_webhooks.endpoints_per_store', 5)) {
                throw Problem::conflict('endpoint-limit', 'This store has the most webhook endpoints it can have.');
            }
            $secret = self::newSecret();

            return [WebhookEndpoint::query()->create(['store_id' => $store->id, 'url' => $url, 'secret' => $secret, 'events' => array_values(array_intersect(self::EVENTS, $events)), 'active' => true, 'created_by' => $actorId]), $secret];
        });
        $this->audit->workspace($store->workspace_id, 'commerce.webhook_created', $actorId, null, ['store_id' => $store->id, 'url' => self::safeUrlForLog($url)]);

        return [$endpoint, $secret];
    }

    public function rotateSecret(WebhookEndpoint $endpoint, ?string $actorId): string
    {
        $secret = self::newSecret();
        $endpoint->update(['secret' => $secret]);
        $this->audit->workspace($endpoint->workspace_id, 'commerce.webhook_secret_rotated', $actorId, null, ['store_id' => $endpoint->store_id, 'url' => self::safeUrlForLog($endpoint->url)]);

        return $secret;
    }

    public function delete(WebhookEndpoint $endpoint, ?string $actorId): void
    {
        $endpoint->delete();
        $this->audit->workspace($endpoint->workspace_id, 'commerce.webhook_deleted', $actorId, null, ['store_id' => $endpoint->store_id, 'url' => self::safeUrlForLog($endpoint->url)]);
    }

    /**
     * Queues an event to every active endpoint of the store that wants it (one set-based insert).
     *
     * @param  array<string, mixed>  $data
     * @return int deliveries queued
     */
    public function enqueue(string $storeId, string $event, array $data): int
    {
        $endpoints = WebhookEndpoint::query()->where('store_id', $storeId)->where('active', true)->get(['id', 'workspace_id', 'events']);
        $eventId = (string) Str::uuid();
        $rows = [];
        foreach ($endpoints as $e) {
            if (in_array($event, $e->events, true)) {
                $rows[] = self::row($e, $event, $eventId, ['id' => $eventId, 'type' => $event, 'created_at' => now()->toIso8601String(), 'store_id' => $storeId, 'data' => $data]);
            }
        }

        return $this->queue($rows);
    }

    public function ping(WebhookEndpoint $endpoint): WebhookDelivery
    {
        $eventId = (string) Str::uuid();
        $row = self::row($endpoint, 'ping', $eventId, ['id' => $eventId, 'type' => 'ping', 'created_at' => now()->toIso8601String(), 'store_id' => $endpoint->store_id, 'data' => (object) []]);
        DeliverStoreWebhooks::turns()->wake($endpoint->id);
        $this->queue([$row]);

        return WebhookDelivery::query()->where('id', $row['id'])->firstOrFail();
    }

    /** The same event again (same event id), signed when it is sent. */
    public function replay(WebhookDelivery $delivery): WebhookDelivery
    {
        if ($delivery->status === 'pending') {
            throw Problem::conflict('delivery-pending', 'This delivery is still being retried.');
        }
        $endpoint = WebhookEndpoint::query()->findOrFail($delivery->endpoint_id);
        $row = self::row($endpoint, $delivery->event, $delivery->event_id, $delivery->payload);
        DeliverStoreWebhooks::turns()->wake($endpoint->id);
        $this->queue([$row]);

        return WebhookDelivery::query()->where('id', $row['id'])->firstOrFail();
    }

    /** @return array<string, mixed> */
    public static function presentEndpoint(WebhookEndpoint $e): array
    {
        return [
            'id' => $e->id, 'url' => $e->url, 'events' => array_values($e->events), 'active' => $e->active,
            'consecutive_failures' => $e->consecutive_failures, 'last_delivery_at' => $e->last_delivery_at?->toIso8601String(),
            'created_at' => $e->created_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentDelivery(WebhookDelivery $d): array
    {
        return [
            'id' => $d->id, 'event' => $d->event, 'event_id' => $d->event_id, 'status' => $d->status, 'attempts' => $d->attempts,
            'next_attempt_at' => $d->status === 'pending' ? $d->next_attempt_at?->toIso8601String() : null,
            'response_status' => $d->response_status, 'response_excerpt' => $d->response_excerpt, 'error' => $d->error,
            'duration_ms' => $d->duration_ms, 'created_at' => $d->created_at->toIso8601String(), 'delivered_at' => $d->delivered_at?->toIso8601String(),
        ];
    }

    /** The host and path only: a URL may carry a token in its query. */
    public static function safeUrlForLog(string $url): string
    {
        $p = parse_url($url) ?: [];

        return ($p['host'] ?? '').($p['path'] ?? '');
    }

    private static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function row(WebhookEndpoint $e, string $event, string $eventId, array $payload): array
    {
        return [
            'id' => (string) Str::uuid7(), 'workspace_id' => $e->workspace_id, 'endpoint_id' => $e->id, 'event' => $event, 'event_id' => $eventId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now(),
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function queue(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        DB::table('commerce_webhook_deliveries')->insert($rows);
        DeliverStoreWebhooks::dispatch((string) $rows[0]['workspace_id'])->afterCommit();

        return count($rows);
    }
}
