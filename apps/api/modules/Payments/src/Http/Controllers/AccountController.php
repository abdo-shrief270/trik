<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Payments\Application\Contracts\GatewayCapability;
use Modules\Payments\Application\GatewayAccounts;
use Modules\Payments\Application\PaymentGateways;
use Modules\Payments\Infrastructure\Models\Account;

/** The seller's payment gateway accounts (#205, ADR 0005): connect, change, disconnect. Credentials are never returned. */
final class AccountController
{
    public function index(GatewayAccounts $accounts, PaymentGateways $providers): JsonResponse
    {
        return response()->json([
            'data' => array_map(fn (Account $a): array => $this->present($a, $providers), $accounts->all()),
            'meta' => ['gateways' => array_values(array_map(fn (string $key): array => [
                'key' => $key,
                'name' => $providers->get($key)?->name(),
                'capabilities' => array_map(fn (GatewayCapability $c): string => $c->value, $providers->get($key)?->capabilities() ?? []),
                'credentials' => array_keys($providers->get($key)?->credentialRules() ?? []),
            ], array_keys($providers->enabled())))],
        ]);
    }

    public function store(Request $request, GatewayAccounts $accounts, PaymentGateways $providers): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'max:32'],
            'label' => ['sometimes', 'nullable', 'string', 'max:80'],
            'credentials' => ['required', 'array'],
            'is_default' => ['sometimes', 'boolean'],
        ]);
        [$account, $secret] = $accounts->connect($data['provider'], $data['label'] ?? null, $data['credentials'], (bool) ($data['is_default'] ?? false), self::actor($request));

        return response()->json(['data' => [...$this->present($account, $providers), 'webhook_secret' => $secret]], 201);
    }

    public function update(Request $request, string $account, GatewayAccounts $accounts, PaymentGateways $providers): JsonResponse
    {
        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:80'],
            'credentials' => ['sometimes', 'array'],
            'is_default' => ['sometimes', 'boolean'],
            'rotate_webhook_secret' => ['sometimes', 'boolean'],
        ]);
        [$model, $secret] = $accounts->update($account, $data['label'] ?? null, $data['credentials'] ?? null,
            array_key_exists('is_default', $data) ? (bool) $data['is_default'] : null, (bool) ($data['rotate_webhook_secret'] ?? false), self::actor($request));

        return response()->json(['data' => [...$this->present($model, $providers), ...($secret === null ? [] : ['webhook_secret' => $secret])]]);
    }

    public function destroy(Request $request, string $account, GatewayAccounts $accounts): Response
    {
        $accounts->disconnect($account, self::actor($request));

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function present(Account $account, PaymentGateways $providers): array
    {
        $provider = $providers->get($account->provider);

        return [...$account->toApi(), 'name' => $provider?->name(),
            'capabilities' => array_map(fn (GatewayCapability $c): string => $c->value, $provider?->capabilities() ?? [])];
    }

    private static function actor(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
