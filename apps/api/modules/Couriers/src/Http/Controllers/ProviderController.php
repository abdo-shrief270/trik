<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Modules\Couriers\Application\CourierProviders;
use Modules\Couriers\Infrastructure\Models\Account;

/**
 * The couriers a person who books shipments can choose (`couriers.shipments.create`): each courier's key, name, whether
 * this workspace may use it (a System Lab workspace: the fake courier only) and whether the seller connected an account
 * with it. Nothing about the accounts themselves (no credentials, secrets, labels or ids): `GET /couriers/accounts` and
 * the settings stay with the permissions that guard them.
 */
final class ProviderController
{
    public function index(CourierProviders $providers, TenantContext $tenant): JsonResponse
    {
        $ws = $tenant->require();
        $connected = [];
        foreach (Account::query()->where('status', 'active')->get(['provider']) as $account) {
            $connected[$account->provider] = true;
        }

        return response()->json(['data' => array_values(array_map(fn (string $key): array => [
            'key' => $key,
            'name' => $providers->get($key)?->name() ?? $key,
            'enabled' => $providers->forWorkspace($ws, $key) !== null,
            'connected' => isset($connected[$key]),
        ], $providers->keys()))]);
    }
}
