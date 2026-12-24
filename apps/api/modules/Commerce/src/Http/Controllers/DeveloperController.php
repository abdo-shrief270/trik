<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Commerce\Application\Outbound\OutboundWebhooks;
use Modules\Commerce\Application\StoreApi\StoreApiKeys;
use Modules\Commerce\Application\StorePresenter;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Commerce\Infrastructure\Models\WebhookDelivery;
use Modules\Commerce\Infrastructure\Models\WebhookEndpoint;

/**
 * Custom stores (#121) and every store's developer tools: API keys and signed outbound webhooks with their delivery
 * log. Members with commerce.stores.manage; another workspace's store, key, endpoint or delivery is a 404.
 */
final class DeveloperController
{
    /** What the pages inside the store let a key do that the app guards with permissions of their own. */
    private const array PAGES_NEED = [
        'pages:read' => ['orders.orders.view', 'confirmation.settings.view'],
        'pages:write' => ['orders.orders.confirm', 'confirmation.settings.manage', 'whatsapp.numbers.manage'],
    ];

    public function __construct(private readonly StorePresenter $presenter) {}

    public function createStore(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:1', 'max:80']]);
        $limit = (int) config('commerce.store_api.custom_stores_per_workspace', 10);
        if (Store::query()->where('platform', Platform::Custom)->where('status', StoreStatus::Active)->count() >= $limit) {
            throw Problem::conflict('store-limit', 'This workspace has the most custom stores it can have.');
        }
        $store = Store::query()->create([
            'platform' => Platform::Custom, 'shop_domain' => 'custom-'.Str::uuid(), 'name' => trim($data['name']), 'scopes' => '',
            'status' => StoreStatus::Active, 'installed_by' => (string) $request->user()?->getAuthIdentifier(), 'installed_at' => now(),
            'backfill' => ['status' => 'unsupported'],
        ]);

        return response()->json(['data' => $this->presenter->present($store)], 201);
    }

    public function keys(string $store): JsonResponse
    {
        $model = $this->store($store);

        return response()->json(['data' => StoreApiKey::query()->where('store_id', $model->id)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()
            ->map(fn (StoreApiKey $k): array => StoreApiKeys::present($k))->values()]);
    }

    public function createKey(Request $request, string $store, StoreApiKeys $keys): JsonResponse
    {
        $model = $this->store($store, active: true);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', 'distinct', Rule::in(StoreApiKeys::SCOPES)],
        ]);
        $pages = array_intersect(array_keys(self::PAGES_NEED), $data['scopes']);
        if ($pages !== [] && ! Features::enabled('store_pages', $model->workspace_id)) {
            throw Problem::invalid(['scopes' => ['Trik\'s pages inside the store are not on for this workspace.']]);
        }
        self::grantable($data['scopes']);
        [$key, $plain] = $keys->create($model, trim($data['name']), array_values($data['scopes']), $this->actor($request));

        return response()->json(['data' => [...StoreApiKeys::present($key), 'key' => $plain]], 201);
    }

    public function rotateKey(Request $request, string $store, string $key, StoreApiKeys $keys): JsonResponse
    {
        $model = $this->store($store, active: true);
        $old = $this->key($model, $key);
        self::grantable(array_values($old->scopes));
        [$new, $plain] = $keys->rotate($model, $old, $this->actor($request));

        return response()->json(['data' => [...StoreApiKeys::present($new), 'key' => $plain]], 201);
    }

    /**
     * The grant ceiling for the scopes of the store's pages (rotating is how somebody would get the secret of a key made by a
     * member with more permissions). The store API's own scopes need commerce.stores.manage, as always.
     *
     * @param  list<string>  $scopes
     */
    private static function grantable(array $scopes): void
    {
        foreach (self::PAGES_NEED as $scope => $permissions) {
            if (in_array($scope, $scopes, true) && array_filter($permissions, fn (string $p): bool => ! Gate::allows($p)) !== []) {
                throw Problem::forbidden('scope-not-allowed', "You can only give a key what you can do yourself. Not allowed: {$scope}.");
            }
        }
    }

    public function revokeKey(Request $request, string $store, string $key, StoreApiKeys $keys): Response
    {
        $model = $this->store($store);
        $keys->revoke($model, $this->key($model, $key), $this->actor($request));

        return response()->noContent();
    }

    public function webhooks(string $store): JsonResponse
    {
        $model = $this->store($store);

        return response()->json(['data' => WebhookEndpoint::query()->where('store_id', $model->id)->orderBy('created_at')->get()
            ->map(fn (WebhookEndpoint $e): array => OutboundWebhooks::presentEndpoint($e))->values()]);
    }

    public function createWebhook(Request $request, string $store, OutboundWebhooks $webhooks): JsonResponse
    {
        $model = $this->store($store, active: true);
        $data = $request->validate([
            'url' => ['required', 'string', 'max:500', 'url:https'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'distinct', Rule::in(OutboundWebhooks::EVENTS)],
        ]);
        [$endpoint, $secret] = $webhooks->create($model, $data['url'], array_values($data['events']), $this->actor($request));

        return response()->json(['data' => [...OutboundWebhooks::presentEndpoint($endpoint), 'secret' => $secret]], 201);
    }

    public function updateWebhook(Request $request, string $store, string $endpoint, OutboundWebhooks $webhooks): JsonResponse
    {
        $model = $this->endpoint($this->store($store), $endpoint);
        $data = $request->validate([
            'url' => ['sometimes', 'string', 'max:500', 'url:https'],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['string', 'distinct', Rule::in(OutboundWebhooks::EVENTS)],
            'active' => ['sometimes', 'boolean'],
        ]);
        if ($data === []) {
            throw Problem::invalid(['url' => ['Send at least one of url, events, active.']]);
        }
        if (isset($data['url'])) {
            $webhooks->checkUrl($data['url']);
        }
        $changes = array_filter([
            'url' => $data['url'] ?? null,
            'events' => isset($data['events']) ? array_values(array_intersect(OutboundWebhooks::EVENTS, $data['events'])) : null,
            'active' => isset($data['active']) ? (bool) $data['active'] : null,
        ], fn (mixed $v): bool => $v !== null);
        if (($changes['active'] ?? false) === true) {
            $changes['consecutive_failures'] = 0;
        }
        $model->update($changes);

        return response()->json(['data' => OutboundWebhooks::presentEndpoint($model)]);
    }

    public function deleteWebhook(Request $request, string $store, string $endpoint, OutboundWebhooks $webhooks): Response
    {
        // like every other id here, another workspace's (or an already removed) endpoint is a 404, never a silent 204
        $webhooks->delete($this->endpoint($this->store($store), $endpoint), $this->actor($request));

        return response()->noContent();
    }

    public function rotateSecret(Request $request, string $store, string $endpoint, OutboundWebhooks $webhooks): JsonResponse
    {
        $model = $this->endpoint($this->store($store), $endpoint);
        $secret = $webhooks->rotateSecret($model, $this->actor($request));

        return response()->json(['data' => [...OutboundWebhooks::presentEndpoint($model), 'secret' => $secret]]);
    }

    public function test(string $store, string $endpoint, OutboundWebhooks $webhooks): JsonResponse
    {
        $model = $this->endpoint($this->store($store, active: true), $endpoint);
        $this->limit('commerce-webhook-test:'.$model->id, 10);
        if (! $model->active) {
            throw Problem::conflict('endpoint-disabled', 'Turn the endpoint on first.');
        }

        return response()->json(['data' => OutboundWebhooks::presentDelivery($webhooks->ping($model))], 202);
    }

    public function deliveries(Request $request, string $store, string $endpoint): JsonResponse
    {
        $model = $this->endpoint($this->store($store), $endpoint);
        $data = $request->validate(['status' => ['sometimes', 'in:pending,delivered,failed']]);
        $query = WebhookDelivery::query()->where('endpoint_id', $model->id)
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']));

        // ids are UUIDv7 (time ordered): newest first by id alone
        $page = $query->orderByDesc('id')->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (WebhookDelivery $d): array => OutboundWebhooks::presentDelivery($d));
    }

    public function replay(string $store, string $endpoint, string $delivery, OutboundWebhooks $webhooks): JsonResponse
    {
        $model = $this->endpoint($this->store($store, active: true), $endpoint);
        $this->limit('commerce-webhook-replay:'.$model->id, 30);
        $found = Str::isUuid($delivery) ? WebhookDelivery::query()->where('endpoint_id', $model->id)->find($delivery) : null;
        if ($found === null) {
            throw Problem::notFound('delivery-not-found', 'No such delivery.');
        }

        return response()->json(['data' => OutboundWebhooks::presentDelivery($webhooks->replay($found))], 202);
    }

    private function store(string $id, bool $active = false): Store
    {
        // another workspace's store is invisible here (row-level security): a 404 like any unknown id
        $model = Str::isUuid($id) ? Store::query()->find($id) : null;
        // a store whose connector is switched off for the workspace is as good as unknown
        $feature = $model?->platform->feature();
        if ($model === null || ($feature !== null && ! Features::enabled($feature, $model->workspace_id))) {
            throw Problem::notFound('store-not-found', 'No such store.');
        }
        if ($active && $model->status !== StoreStatus::Active) {
            throw Problem::conflict('store-not-connected', 'Reconnect the store first.');
        }

        return $model;
    }

    private function key(Store $store, string $id): StoreApiKey
    {
        $key = Str::isUuid($id) ? StoreApiKey::query()->where('store_id', $store->id)->find($id) : null;

        return $key ?? throw Problem::notFound('key-not-found', 'No such key.');
    }

    private function endpoint(Store $store, string $id): WebhookEndpoint
    {
        $endpoint = Str::isUuid($id) ? WebhookEndpoint::query()->where('store_id', $store->id)->find($id) : null;

        return $endpoint ?? throw Problem::notFound('endpoint-not-found', 'No such webhook endpoint.');
    }

    private function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : (string) $id;
    }

    /** Per endpoint, after the workspace check (CLAUDE.md: rate limiters keyed by workspace data run in the controller). */
    private function limit(string $key, int $perMinute): void
    {
        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many requests. Try again in a minute.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
    }
}
