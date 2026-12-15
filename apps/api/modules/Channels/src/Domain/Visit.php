<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/** A request on a public link: a person or not (ClickFilter), who (a salted daily hash, never the IP), which language. */
final readonly class Visit
{
    public function __construct(public bool $person, public string $visitor, public string $language) {}

    /** The visitor's daily hash: the day, IP and browser under the app's key; it can't be turned back into an IP. */
    public static function visitor(string $key, string $day, ?string $ip, ?string $userAgent): string
    {
        return substr(hash_hmac('sha256', $day.'|'.$ip.'|'.$userAgent, $key), 0, 32);
    }
}
