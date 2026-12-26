<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use Modules\Payments\Application\Contracts\PaymentGateway;
use Modules\Payments\Infrastructure\Gateways\FakeGateway;
use Modules\Payments\Infrastructure\Gateways\PaymobGateway;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * The gateways a seller can connect (#205): the fake one outside production, and Paymob when PAYMENTS_PAYMOB_ENABLED
 * (untested against the live API). System Lab workspaces only ever get the fake one: a lab never takes real money.
 */
final class PaymentGateways
{
    /** @return array<string, PaymentGateway> key => gateway */
    public function enabled(): array
    {
        $gateways = [];
        if (! app()->environment('production')) {
            $gateways['fake'] = app(FakeGateway::class);
        }
        if ((bool) config('payments.paymob.enabled', false)) {
            $gateways['paymob'] = app(PaymobGateway::class);
        }

        return $gateways;
    }

    /** Whether a shop can connect a real gateway here. */
    public function ready(): bool
    {
        return array_diff(array_keys($this->enabled()), ['fake']) !== [];
    }

    public function get(string $key): ?PaymentGateway
    {
        return $this->enabled()[$key] ?? null;
    }

    /** The gateway a workspace may use: in a System Lab workspace only the fake one. */
    public function forWorkspace(string $workspaceId, string $key): ?PaymentGateway
    {
        if ($key !== 'fake' && app(SandboxWorkspaces::class)->is($workspaceId)) {
            return null;
        }

        return $this->get($key);
    }
}
