<?php

declare(strict_types=1);

namespace App\Support\Http;

/** Resolves a host name to its addresses (A and AAAA). SafeUrl checks every one of them. */
interface HostResolver
{
    /** @return list<string> IPv4 and IPv6 addresses; empty when the name does not resolve */
    public function resolve(string $host): array;
}
