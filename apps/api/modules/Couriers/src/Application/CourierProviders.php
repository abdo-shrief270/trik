<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Infrastructure\Providers\BostaCourier;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * The courier connectors this installation offers: the fake one outside production (COURIERS_FAKE_ENABLED) and Bosta
 * when COURIERS_BOSTA_ENABLED (untested against the live API). System Lab workspaces only ever get the fake one: a lab
 * never books a real parcel.
 */
final class CourierProviders
{
    /** @return array<string, CourierProvider> key => provider */
    public function enabled(): array
    {
        $providers = [];
        // never in production, whatever the setting says: a booking there would be a parcel nobody collects
        if ((bool) config('trik.couriers.fake.enabled', false) && ! app()->isProduction()) {
            $providers['fake'] = app(FakeCourier::class);
        }
        if ((bool) config('trik.couriers.bosta.enabled', false)) {
            $providers['bosta'] = app(BostaCourier::class);
        }

        return $providers;
    }

    public function get(string $key): ?CourierProvider
    {
        return $this->enabled()[$key] ?? null;
    }

    /** The provider a workspace may use: in a System Lab workspace only the fake one. */
    public function forWorkspace(string $workspaceId, string $key): ?CourierProvider
    {
        if ($key !== 'fake' && app(SandboxWorkspaces::class)->is($workspaceId)) {
            return null;
        }

        return $this->get($key);
    }

    /** Whether a shop can connect a real courier here. */
    public function ready(): bool
    {
        return array_diff($this->keys(), ['fake']) !== [];
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->enabled());
    }
}
