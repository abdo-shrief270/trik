<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Cache\Generational;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Tenancy\TenantContext;
use App\Support\Webhooks\UrlForLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Developer\Application\Jobs\DeliverWebhooks;
use Modules\Developer\Domain\EventType;
use Modules\Developer\Domain\Scope;
use Modules\Developer\Infrastructure\Models\ApiKey;
use Modules\Developer\Infrastructure\Models\WebhookDelivery;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * Webhook subscriptions (#285) and Zapier/Make/n8n REST hooks (#208): an https address on a public host (SafeUrl, again
 * on every attempt), the events it wants (`order.*` and `*` allowed), a `whsec_` secret shown once and stored
 * encrypted. Events are queued as deliveries (one set-based insert) and sent by DeliverWebhooks: signed, retried with
 * backoff, logged, replayable. A subscription failing for days without a success is switched off and the owners told.
 * Lab workspaces never call out. Call inside the workspace.
 */
final class Webhooks
{
    private const string INDEX = 'developer-webhooks';

    /**
     * The index is rebuilt at least this often, so a member's demotion (their app webhooks stop revealing phones, their
     * keys' hooks lose scopes) reaches webhooks within this time; API requests see it at once (KeyCeiling).
     */
    private const int INDEX_TTL = 600;

    public function __construct(private readonly SafeUrl $safe, private readonly AuditLog $audit, private readonly SandboxWorkspaces $sandbox, private readonly TenantContext $tenant, private readonly KeyCeiling $ceiling) {}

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
     * @param  list<string>  $events  names or wildcards
     * @return array{0: WebhookSubscription, 1: string} the subscription and its secret (shown once)
     */
    public function create(string $workspaceId, string $url, array $events, ?string $description, string $source, ?string $keyId, ?string $actorId): array
    {
        $expanded = self::events($events);
        $this->checkUrl($url);
        [$sub, $secret] = DB::transaction(function () use ($url, $expanded, $description, $source, $keyId, $actorId, $workspaceId): array {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['developer-webhooks']);
            if (WebhookSubscription::query()->count() >= (int) config('developer.webhooks.subscriptions_per_workspace', 20)) {
                throw Problem::conflict('subscription-limit', 'This workspace has the most webhook subscriptions it can have. Delete one first.');
            }
            $secret = 'whsec_'.Str::random(40);
            $sub = WebhookSubscription::query()->create([
                'url' => $url, 'secret' => $secret, 'events' => $expanded, 'description' => $description, 'source' => $source,
                'key_id' => $keyId, 'active' => true, 'created_by' => $actorId,
            ]);
            Generational::invalidate(self::INDEX, $workspaceId);

            return [$sub, $secret];
        });
        $this->audit->workspace($workspaceId, 'developer.webhook_created', $actorId, null, ['url' => UrlForLog::of($url), 'events' => $expanded, 'source' => $source]);

        return [$sub, $secret];
    }

    /**
     * Address, events, description, or on/off. Switching a subscription back on clears its failure streak.
     *
     * @param  array{url?: string, events?: list<string>, description?: string|null, active?: bool}  $data
     */
    public function update(WebhookSubscription $sub, array $data, ?string $actorId): WebhookSubscription
    {
        if (isset($data['url'])) {
            $this->checkUrl($data['url']);
        }
        $changes = array_intersect_key($data, array_flip(['url', 'description', 'active']));
        if (isset($data['url']) && $data['url'] !== $sub->url && $sub->key_id === null) {
            // a new receiver gets what the member who pointed it there may see (never the maker's phones and emails)
            $changes['created_by'] = $actorId;
        }
        if (isset($data['events'])) {
            $changes['events'] = self::events($data['events']);
        }
        if (($data['active'] ?? null) === true && ! $sub->active) {
            $changes += ['consecutive_failures' => 0, 'failing_since' => null, 'disabled_at' => null, 'disabled_reason' => null];
        }
        DB::transaction(function () use ($sub, $changes): void {
            $sub->update($changes);
            Generational::invalidate(self::INDEX, $sub->workspace_id);
        });
        $this->audit->workspace($sub->workspace_id, 'developer.webhook_updated', $actorId, null, ['url' => UrlForLog::of($sub->url), 'changed' => array_keys($changes)]);

        return $sub;
    }

    public function rotateSecret(WebhookSubscription $sub, ?string $actorId): string
    {
        $secret = 'whsec_'.Str::random(40);
        $sub->update(['secret' => $secret]);
        $this->audit->workspace($sub->workspace_id, 'developer.webhook_secret_rotated', $actorId, null, ['url' => UrlForLog::of($sub->url)]);

        return $secret;
    }

    public function delete(WebhookSubscription $sub, ?string $actorId): void
    {
        DB::transaction(function () use ($sub): void {
            $sub->delete();
            Generational::invalidate(self::INDEX, $sub->workspace_id);
        });
        $this->audit->workspace($sub->workspace_id, 'developer.webhook_deleted', $actorId, null, ['url' => UrlForLog::of($sub->url), 'source' => $sub->source]);
    }

    /** The REST hooks a key made (its revocation removes them). */
    public function removeHooksOf(string $keyId): int
    {
        return DB::transaction(function () use ($keyId): int {
            $removed = WebhookSubscription::query()->where('key_id', $keyId)->where('source', 'hook')->delete();
            if ($removed > 0) {
                Generational::invalidate(self::INDEX, $this->tenant->require());
            }

            return (int) $removed;
        });
    }

    /** Switched off after sustained failures (DeliverWebhooks): the index forgets it at once. */
    public function disable(WebhookSubscription $sub, string $reason): void
    {
        DB::transaction(function () use ($sub, $reason): void {
            $sub->update(['active' => false, 'disabled_at' => now(), 'disabled_reason' => $reason]);
            Generational::invalidate(self::INDEX, $sub->workspace_id);
        });
        $this->audit->workspace($sub->workspace_id, 'developer.webhook_disabled', null, null, ['url' => UrlForLog::of($sub->url), 'reason' => $reason, 'failures' => $sub->consecutive_failures]);
    }

    /** Does any active subscription of the workspace want this event? One cached read; nothing when the feature is off. */
    public function wants(string $workspaceId, string $event): bool
    {
        foreach ($this->index($workspaceId) as $s) {
            if (in_array($event, $s['events'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Queues an event to every active subscription that wants it (one insert). Hooks whose key can't see customers'
     * personal data (no `contacts.pii`) get phones and emails masked.
     *
     * @param  array<string, mixed>  $data
     * @return int deliveries queued
     */
    public function enqueue(string $workspaceId, string $event, array $data): int
    {
        $targets = array_values(array_filter($this->index($workspaceId), fn (array $s): bool => in_array($event, $s['events'], true)));
        if ($targets === [] || $this->sandbox->is($workspaceId)) {
            return 0;
        }
        $eventId = (string) Str::uuid();
        $at = now()->toIso8601String();
        $rows = [];
        foreach ($targets as $s) {
            $payload = ['id' => $eventId, 'type' => $event, 'created_at' => $at, 'workspace_id' => $workspaceId,
                'data' => $s['pii'] ? $data : self::mask($data)];
            $rows[] = self::row($workspaceId, $s['id'], $event, $eventId, $payload);
        }

        return $this->queue($workspaceId, $rows);
    }

    public function ping(WebhookSubscription $sub): WebhookDelivery
    {
        $eventId = (string) Str::uuid();
        $row = self::row($sub->workspace_id, $sub->id, 'ping', $eventId, ['id' => $eventId, 'type' => 'ping', 'created_at' => now()->toIso8601String(), 'workspace_id' => $sub->workspace_id, 'data' => (object) []]);
        DeliverWebhooks::turns()->wake($sub->id);
        $this->queue($sub->workspace_id, [$row]);

        return WebhookDelivery::query()->whereKey($row['id'])->firstOrFail();
    }

    /** The same event again (same event id, so receivers can de-duplicate), signed when it is sent. */
    public function replay(WebhookDelivery $delivery): WebhookDelivery
    {
        if ($delivery->status === 'pending') {
            throw Problem::conflict('delivery-pending', 'This delivery is still being retried.');
        }
        $row = self::row($delivery->workspace_id, $delivery->subscription_id, $delivery->event, $delivery->event_id, $delivery->payload);
        DeliverWebhooks::turns()->wake($delivery->subscription_id);
        $this->queue($delivery->workspace_id, [$row]);

        return WebhookDelivery::query()->whereKey($row['id'])->firstOrFail();
    }

    /** @return array<string, mixed> */
    public static function presentSubscription(WebhookSubscription $s): array
    {
        return [
            'id' => $s->id, 'url' => $s->url, 'events' => array_values($s->events), 'description' => $s->description, 'source' => $s->source,
            'active' => $s->active, 'consecutive_failures' => $s->consecutive_failures, 'failing_since' => $s->failing_since?->toIso8601String(),
            'disabled_at' => $s->disabled_at?->toIso8601String(), 'disabled_reason' => $s->disabled_reason,
            'last_delivery_at' => $s->last_delivery_at?->toIso8601String(), 'created_at' => $s->created_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentDelivery(WebhookDelivery $d): array
    {
        return [
            'id' => $d->id, 'subscription_id' => $d->subscription_id, 'event' => $d->event, 'event_id' => $d->event_id, 'status' => $d->status, 'attempts' => $d->attempts,
            'next_attempt_at' => $d->status === 'pending' ? $d->next_attempt_at?->toIso8601String() : null,
            'response_status' => $d->response_status, 'response_excerpt' => $d->response_excerpt, 'error' => $d->error,
            'duration_ms' => $d->duration_ms, 'created_at' => $d->created_at->toIso8601String(), 'delivered_at' => $d->delivered_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $events
     * @return list<string>
     */
    public static function events(array $events): array
    {
        $unknown = array_values(array_filter($events, fn (string $e): bool => EventType::expand([$e]) === []));
        if ($unknown !== []) {
            throw Problem::unprocessable('unknown-event', 'Unknown event: '.implode(', ', $unknown).'.', ['events' => $unknown]);
        }
        $expanded = EventType::expand($events);
        if ($expanded === []) {
            throw Problem::unprocessable('no-events', 'Choose at least one event.');
        }

        return $expanded;
    }

    /**
     * The workspace's active subscriptions as [id, events, pii], cached (Generational, bumped on every change; REST
     * hooks of a key that expired drop out at once, a demotion within INDEX_TTL).
     *
     * @return list<array{id: string, events: list<string>, pii: bool}>
     */
    private function index(string $workspaceId): array
    {
        if (! Features::enabled('developer_api', $workspaceId)) {
            return [];
        }

        $index = Generational::remember(self::INDEX, $workspaceId, self::INDEX_TTL, function () use ($workspaceId): array {
            $subs = WebhookSubscription::query()->where('active', true)->get(['id', 'events', 'source', 'key_id', 'created_by']);
            $keyIds = $subs->pluck('key_id')->filter()->unique()->values()->all();
            $keys = $keyIds === [] ? collect() : ApiKey::query()->whereIn('id', $keyIds)->get(['id', 'scopes', 'created_by', 'expires_at', 'revoked_at'])->keyBy('id');
            $out = [];
            foreach ($subs as $s) {
                if ($s->key_id !== null) {
                    // a REST hook goes with its key: not once the key stops working, and with only what the key may see
                    $key = $keys[$s->key_id] ?? null;
                    $scopes = $key === null || $key->revoked_at !== null ? null : $this->ceiling->scopes($workspaceId, $key->created_by, array_values($key->scopes));
                    if ($scopes === null) {
                        continue;
                    }
                    $out[] = ['id' => $s->id, 'events' => array_values($s->events), 'pii' => in_array(Scope::PII, $scopes, true), 'until' => $key?->expires_at?->getTimestamp()];

                    continue;
                }
                // made in the app: customers' phones and emails as the member who made it sees them
                $out[] = ['id' => $s->id, 'events' => array_values($s->events), 'pii' => $this->ceiling->revealsPersonalData($workspaceId, $s->created_by), 'until' => null];
            }

            return $out;
        });

        $now = now()->getTimestamp();

        return array_values(array_map(fn (array $s): array => ['id' => $s['id'], 'events' => $s['events'], 'pii' => $s['pii']],
            array_filter($index, fn (array $s): bool => ($s['until'] ?? null) === null || $s['until'] > $now)));
    }

    /**
     * Phones and emails masked anywhere in the data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function mask(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $data[$k] = self::mask($v);
            } elseif (is_string($v) && in_array($k, ['phone', 'from', 'to', 'customer_phone'], true)) {
                $data[$k] = PersonalDataMask::phone($v, false);
            } elseif (is_string($v) && $k === 'email') {
                $data[$k] = PersonalDataMask::email($v, false);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function row(string $workspaceId, string $subscriptionId, string $event, string $eventId, array $payload): array
    {
        return [
            'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'subscription_id' => $subscriptionId, 'event' => $event, 'event_id' => $eventId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now(),
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function queue(string $workspaceId, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        DB::table('developer_webhook_deliveries')->insert($rows);
        DeliverWebhooks::dispatch($workspaceId)->afterCommit();

        return count($rows);
    }
}
