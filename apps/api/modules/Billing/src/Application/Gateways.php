<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\Application\Contracts\GatewayUnavailable;
use Modules\Billing\Application\Contracts\PaymentGateway;
use Modules\Billing\Infrastructure\Gateways\FakeGateway;
use Modules\Billing\Infrastructure\Gateways\FawryGateway;
use Modules\Billing\Infrastructure\Gateways\InstaPayGateway;
use Modules\Billing\Infrastructure\Gateways\PaymobGateway;

/** The gateways Trik knows (#149) and the one in use (`billing.gateway`). Stateless. */
final class Gateways
{
    public const array NAMES = ['fake', 'paymob', 'fawry', 'instapay'];

    public function current(): PaymentGateway
    {
        return $this->get((string) config('billing.gateway', 'fake'));
    }

    public function currentName(): string
    {
        return (string) config('billing.gateway', 'fake');
    }

    /** @throws GatewayUnavailable an unknown name */
    public function get(string $name): PaymentGateway
    {
        return match ($name) {
            'fake' => app(FakeGateway::class),
            'paymob' => app(PaymobGateway::class),
            'fawry' => app(FawryGateway::class),
            'instapay' => app(InstaPayGateway::class),
            default => throw new GatewayUnavailable("Unknown payment gateway {$name}."),
        };
    }
}
