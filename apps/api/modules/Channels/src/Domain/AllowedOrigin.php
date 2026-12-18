<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

use InvalidArgumentException;

/**
 * A website allowed to use a chat widget (#275): `https://shop.example` (scheme, host and port only). Matched exactly
 * against the browser's Origin header, so a look-alike host (shop.example.evil) or another scheme never passes.
 * `http` only for localhost (a seller testing their theme).
 */
final class AllowedOrigin
{
    public static function normalise(string $origin): string
    {
        $origin = strtolower(trim($origin));
        $parts = parse_url($origin);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new InvalidArgumentException('An origin is a scheme and a host, like https://shop.example.');
        }
        $host = $parts['host'];
        $local = in_array($host, ['localhost', '127.0.0.1'], true);
        if ($parts['scheme'] !== 'https' && ! ($parts['scheme'] === 'http' && $local)) {
            throw new InvalidArgumentException('Websites must use https (http only for localhost).');
        }
        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) !== 1 || strlen($host) > 253) {
            throw new InvalidArgumentException('That is not a valid host name.');
        }

        return $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** @param list<string> $allowed already normalised */
    public static function allows(array $allowed, ?string $origin): bool
    {
        if ($origin === null || $origin === '' || strlen($origin) > 300) {
            return false;
        }
        try {
            return in_array(self::normalise($origin), $allowed, true);
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
