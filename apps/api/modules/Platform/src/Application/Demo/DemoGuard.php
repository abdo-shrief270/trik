<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Demo;

/**
 * When `trik:demo` may run. The demo creates logins (with passwords made for this run, printed once) and wipes demo
 * rows with `--fresh`: it must never touch a real installation.
 *  - production: never, whatever the flags. Production is recognised by APP_ENV, and also by its own addresses
 *    (APP_URL or SESSION_DOMAIN on trik.chat or trikhq.cloud): production's database host is a bare Docker service
 *    name (`postgres`), which the host check below allows, so APP_ENV must not be the only thing that stops it;
 *  - an environment other than local, testing or demo, or a database that isn't on this machine (or a Docker
 *    service on the same network): only with `--i-know-this-is-not-production`.
 */
final class DemoGuard
{
    public const string ACKNOWLEDGE = 'i-know-this-is-not-production';

    private const array SAFE_ENVIRONMENTS = ['local', 'testing', 'demo'];

    /** Trik's own production domains: an installation that answers on them is production, whatever APP_ENV says. */
    private const array PRODUCTION_DOMAINS = ['trik.chat', 'trikhq.cloud'];

    /** @return string|null why it must not run, or null when it may */
    public static function refusal(string $environment, string $databaseHost, bool $acknowledged, string $appUrl = '', string $sessionDomain = ''): ?string
    {
        if (strtolower(trim($environment)) === 'production') {
            return 'APP_ENV is production: the demo dataset never runs there.';
        }
        foreach (['APP_URL' => (string) parse_url($appUrl, PHP_URL_HOST), 'SESSION_DOMAIN' => $sessionDomain] as $setting => $host) {
            if (self::isProductionHost($host)) {
                return "{$setting} is on a production domain ({$host}): the demo dataset never runs there.";
            }
        }

        $unusual = [];
        if (! in_array(strtolower(trim($environment)), self::SAFE_ENVIRONMENTS, true)) {
            $unusual[] = "APP_ENV is \"{$environment}\" (expected local, testing or demo)";
        }
        if (! self::isLocalHost($databaseHost)) {
            $unusual[] = "the database host \"{$databaseHost}\" is not this machine or a Docker service";
        }

        if ($unusual !== [] && ! $acknowledged) {
            return implode(' and ', $unusual).'. Check you are not pointing at a real installation, then add --'.self::ACKNOWLEDGE.'.';
        }

        return null;
    }

    /** Loopback, a Docker host alias, a socket path, or a bare service name (no dots: `postgres`, `db`). */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host));

        return $host === ''
            || in_array($host, ['localhost', '127.0.0.1', '::1', 'host.docker.internal'], true)
            || str_starts_with($host, '/')
            || ! str_contains($host, '.');
    }

    /** trik.chat, trikhq.cloud or any of their subdomains (a cookie domain's leading dot is ignored). */
    public static function isProductionHost(string $host): bool
    {
        $host = rtrim(ltrim(strtolower(trim($host)), '.'), '.');
        foreach (self::PRODUCTION_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }
}
