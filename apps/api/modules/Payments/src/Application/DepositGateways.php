<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use Modules\Payments\Application\Contracts\DepositGateway;
use Modules\Payments\Infrastructure\Gateways\FakeDepositGateway;

/**
 * The deposit gateways Trik knows (#191). Only `fake` today; a real one (Paymob, Fawry, on the seller's own account)
 * is added here with its settings. Links are offered only where `deposit_links` is on and the gateway may run.
 */
final class DepositGateways
{
    public const array NAMES = ['fake'];

    public function get(string $name): ?DepositGateway
    {
        return match ($name) {
            'fake' => app(FakeDepositGateway::class),
            default => null,
        };
    }

    /** The gateway links go through in this workspace, or null when links aren't available. */
    public function forLinks(string $workspaceId): ?DepositGateway
    {
        if (! EnsureFeatureEnabled::enabled('deposit_links', $workspaceId)) {
            return null;
        }
        $gateway = $this->get((string) config('payments.deposit_gateway', 'fake'));

        return $gateway !== null && $gateway->usable() ? $gateway : null;
    }
}
