<?php

declare(strict_types=1);

namespace Modules\Developer\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Http\QueryFlag;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Developer\Application\ApiKeys;
use Modules\Developer\Application\KeyUsage;
use Modules\Developer\Application\Webhooks;
use Modules\Developer\Domain\EventType;
use Modules\Developer\Domain\Scope;
use Modules\Developer\Infrastructure\Models\ApiKey;
use Modules\Developer\Infrastructure\Models\WebhookDelivery;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;

/**
 * Settings → Developers (#286, #285), for members with developer.api.manage (owners and admins): API keys (shown once,
 * scopes within the member's own permissions, rotation, revocation), usage, webhook subscriptions with their delivery
 * log, replay and a test ping. Another workspace's key, subscription or delivery is a 404.
 */
final class SettingsController
{
    /** The scopes and events to choose from. */
    public function catalog(): JsonResponse
    {
        return response()->json(['data' => [
            'scopes' => array_map(fn (string $s): array => ['scope' => $s, 'needs_permission' => Scope::permissionFor($s), 'allowed' => Scope::within([$s], fn (string $p): bool => Gate::allows($p)) !== []], Scope::names()),
            'events' => EventType::ALL,
        ]]);
    }

    public function keys(Request $request, KeyUsage $usage): JsonResponse
    {
        $request->validate(['include_revoked' => QueryFlag::rules()]);

        return response()->json(['data' => ApiKey::query()->when(! $request->boolean('include_revoked'), fn ($q) => $q->whereNull('revoked_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()->map(fn (ApiKey $k): array => ApiKeys::present($k, $usage))->values()]);
    }

    public function createKey(Request $request, ApiKeys $keys, KeyUsage $usage): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'mode' => ['sometimes', 'in:live,test'],
            'scopes' => ['required', 'array', 'min:1', 'max:'.count(Scope::ALL)], 'scopes.*' => ['string', 'max:40'],
            ...self::limitRules(),
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        [$row, $key] = $keys->create(app(TenantContext::class)->require(), [...$data, 'name' => trim($data['name']), 'ip_allowlist' => self::allowlist($data)],
            fn (string $permission): bool => Gate::allows($permission), self::actor($request));

        return response()->json(['data' => [...ApiKeys::present($row, $usage), 'key' => $key]], 201);
    }

    public function updateKey(Request $request, string $key, ApiKeys $keys, KeyUsage $usage): JsonResponse
    {
        $model = self::key($key);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:80'],
            'scopes' => ['sometimes', 'array', 'min:1', 'max:'.count(Scope::ALL)], 'scopes.*' => ['string', 'max:40'],
            ...self::limitRules(),
        ]);
        if (array_key_exists('ip_allowlist', $data)) {
            $data['ip_allowlist'] = self::allowlist($data);
        }

        return response()->json(['data' => ApiKeys::present($keys->update($model, $data, fn (string $permission): bool => Gate::allows($permission), self::actor($request)), $usage)]);
    }

    public function rotateKey(Request $request, string $key, ApiKeys $keys, KeyUsage $usage): JsonResponse
    {
        [$row, $full] = $keys->rotate(self::key($key), fn (string $permission): bool => Gate::allows($permission), self::actor($request));

        return response()->json(['data' => [...ApiKeys::present($row, $usage), 'key' => $full]], 201);
    }

    public function revokeKey(Request $request, string $key, ApiKeys $keys): JsonResponse
    {
        $keys->revoke(self::key($key), self::actor($request));

        return response()->json(null, 204);
    }

    /** Requests per key and month, the last 6 months (UTC). */
    public function usage(KeyUsage $usage): JsonResponse
    {
        $rows = DB::table('developer_api_usage')->where('month', '>=', now()->utc()->startOfMonth()->subMonths(5)->toDateString())
            ->orderBy('month')->get(['key_id', 'month', 'requests']);
        $keys = ApiKey::query()->whereIn('id', $rows->pluck('key_id')->unique()->values()->all())->get(['id', 'name', 'prefix', 'mode'])->keyBy('id');
        $current = now()->utc()->startOfMonth()->toDateString();

        return response()->json(['data' => $rows->map(fn (object $r): array => [
            'key_id' => (string) $r->key_id, 'name' => $keys[$r->key_id]->name ?? null, 'prefix' => $keys[$r->key_id]->prefix ?? null,
            'month' => substr((string) $r->month, 0, 7),
            'requests' => (string) $r->month === $current ? $usage->month((string) $r->key_id) : (int) $r->requests,
        ])->values()]);
    }

    public function webhooks(): JsonResponse
    {
        return response()->json(['data' => WebhookSubscription::query()->orderBy('created_at')->limit(100)->get()
            ->map(fn (WebhookSubscription $s): array => Webhooks::presentSubscription($s))->values()]);
    }

    public function createWebhook(Request $request, Webhooks $webhooks): JsonResponse
    {
        $data = $request->validate(self::webhookRules(true));
        [$sub, $secret] = $webhooks->create(app(TenantContext::class)->require(), $data['url'], array_values($data['events']), $data['description'] ?? null, 'app', null, self::actor($request));

        return response()->json(['data' => [...Webhooks::presentSubscription($sub), 'secret' => $secret]], 201);
    }

    public function updateWebhook(Request $request, string $subscription, Webhooks $webhooks): JsonResponse
    {
        $data = $request->validate([...self::webhookRules(false), 'active' => ['sometimes', 'boolean']]);

        return response()->json(['data' => Webhooks::presentSubscription($webhooks->update(self::subscription($subscription), $data, self::actor($request)))]);
    }

    public function deleteWebhook(Request $request, string $subscription, Webhooks $webhooks): JsonResponse
    {
        $webhooks->delete(self::subscription($subscription), self::actor($request));

        return response()->json(null, 204);
    }

    public function rotateSecret(Request $request, string $subscription, Webhooks $webhooks): JsonResponse
    {
        $sub = self::subscription($subscription);

        return response()->json(['data' => [...Webhooks::presentSubscription($sub), 'secret' => $webhooks->rotateSecret($sub, self::actor($request))]]);
    }

    public function test(string $subscription, Webhooks $webhooks): JsonResponse
    {
        $sub = self::subscription($subscription);
        if (! $sub->active) {
            throw Problem::conflict('subscription-disabled', 'Switch this webhook on before testing it.');
        }

        return response()->json(['data' => Webhooks::presentDelivery($webhooks->ping($sub))], 202);
    }

    public function deliveries(Request $request, string $subscription): JsonResponse
    {
        $sub = self::subscription($subscription);
        $data = $request->validate(['status' => ['sometimes', 'in:pending,delivered,failed'], 'event' => ['sometimes', 'string', 'max:40']]);
        $page = WebhookDelivery::query()->where('subscription_id', $sub->id)
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['event']), fn ($q) => $q->where('event', $data['event']))
            // ids are UUIDv7 (time ordered): newest first by id alone
            ->orderByDesc('id')->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['id' => 'uuid']));

        return CursorPage::response($page, fn (WebhookDelivery $d): array => Webhooks::presentDelivery($d));
    }

    public function replay(string $subscription, string $delivery, Webhooks $webhooks): JsonResponse
    {
        $sub = self::subscription($subscription);
        if (! $sub->active) {
            throw Problem::conflict('subscription-disabled', 'Switch this webhook on before replaying its events.');
        }
        $row = (Str::isUuid($delivery) ? WebhookDelivery::query()->where('subscription_id', $sub->id)->find($delivery) : null) ?? throw Problem::notFound();

        return response()->json(['data' => Webhooks::presentDelivery($webhooks->replay($row))], 202);
    }

    /** @return array<string, list<mixed>> */
    public static function webhookRules(bool $create): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'url' => [$required, 'string', 'max:2048', 'url:https'],
            'events' => [$required, 'array', 'min:1', 'max:'.count(EventType::ALL)], 'events.*' => ['string', 'max:40'],
            'description' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private static function limitRules(): array
    {
        return [
            'ip_allowlist' => ['sometimes', 'nullable', 'array', 'max:'.(int) config('developer.keys.max_allowlist', 20)],
            'ip_allowlist.*' => ['string', 'max:50', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || ! self::cidr($value)) {
                    $fail('Each entry must be an IP address or a CIDR range (203.0.113.0/24).');
                }
            }],
            'rate_limit_per_minute' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.(int) config('developer.keys.max_per_minute', 1200)],
            'monthly_quota' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
        ];
    }

    private static function cidr(string $value): bool
    {
        [$ip, $bits] = array_pad(explode('/', $value, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $max = str_contains((string) $ip, ':') ? 128 : 32;

        return $bits === null || (ctype_digit($bits) && (int) $bits >= ($max === 32 ? 8 : 16) && (int) $bits <= $max);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    private static function allowlist(array $data): ?array
    {
        $list = $data['ip_allowlist'] ?? null;

        return is_array($list) && $list !== [] ? array_values(array_unique(array_map('strval', $list))) : null;
    }

    private static function key(string $id): ApiKey
    {
        return (Str::isUuid($id) ? ApiKey::query()->find($id) : null) ?? throw Problem::notFound();
    }

    private static function subscription(string $id): WebhookSubscription
    {
        return (Str::isUuid($id) ? WebhookSubscription::query()->find($id) : null) ?? throw Problem::notFound();
    }

    private static function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
