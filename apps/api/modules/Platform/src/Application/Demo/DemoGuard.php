<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Demo;

/**
 * When `trik:demo` may run. The demo creates logins with published passwords and wipes demo rows with `--fresh`:
 * it must never touch a real installation.
 *  - production: never, whatever the flags;
 *  - an environment other than local, testing or demo, or a database that isn't on this machine (or a Docker
 *    service on the same network): only with `--i-know-this-is-not-production`.
 */
final class DemoGuard
{
    public const string ACKNOWLEDGE = 'i-know-this-is-not-production';

    private const array SAFE_ENVIRONMENTS = ['local', 'testing', 'demo'];

    /** @return string|null why it must not run, or null when it may */
    public static function refusal(string $environment, string $databaseHost, bool $acknowledged): ?string
    {
        if (strtolower($environment) === 'production') {
            return 'APP_ENV is production: the demo dataset never runs there (it creates accounts with published passwords).';
        }

        $unusual = [];
        if (! in_array(strtolower($environment), self::SAFE_ENVIRONMENTS, true)) {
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
}
