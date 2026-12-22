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

    /**
     * Is $url a page Trik may send a payer to for $gateway's checkout (follow-up 2026-12-22)? https on a host listed in
     * `billing.checkout_hosts.<gateway>` (exact, case-insensitive, no user info, default port). The fake gateway's page is
     * the web app's own: FRONTEND_URL's scheme and host. Anything else (another host, a look-alike, javascript:, a
     * relative URL) is refused.
     */
    public static function checkoutUrlAllowed(string $gateway, string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ($gateway === 'fake') {
            $frontend = parse_url((string) config('app.frontend_url', config('app.url')));
            if (! is_array($frontend) || ! isset($frontend['scheme'], $frontend['host'])) {
                return false;
            }

            return $scheme === strtolower($frontend['scheme']) && $host === strtolower($frontend['host'])
                && ($parts['port'] ?? null) === ($frontend['port'] ?? null);
        }
        if ($scheme !== 'https' || isset($parts['port'])) {
            return false;
        }
        $hosts = config("billing.checkout_hosts.{$gateway}", []);

        return is_array($hosts) && in_array($host, array_map(fn (mixed $h): string => strtolower(trim(is_scalar($h) ? (string) $h : '')), $hosts), true);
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
