<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Infrastructure\Providers\FakeCourier;

/** The courier connectors this installation offers. Only the fake one so far (real ones: #202); off in production. */
final class CourierProviders
{
    /** @return array<string, CourierProvider> key => provider */
    public function enabled(): array
    {
        $providers = [];
        if ((bool) config('trik.couriers.fake.enabled', false)) {
            $providers['fake'] = app(FakeCourier::class);
        }

        return $providers;
    }

    public function get(string $key): ?CourierProvider
    {
        return $this->enabled()[$key] ?? null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->enabled());
    }
}
