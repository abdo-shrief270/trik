<?php

declare(strict_types=1);

namespace App\Support\Http;

use RuntimeException;

/**
 * A user-supplied URL Trik refuses to call (SSRF). The reason is a stable code:
 * `invalid`, `scheme` (https only), `credentials`, `port`, `host` (an IP literal or an internal name),
 * `unresolvable`, `private-address` (any resolved address is private, loopback, link-local, metadata…).
 */
final class UnsafeUrl extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
