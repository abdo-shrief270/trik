<?php

declare(strict_types=1);

namespace App\Support\Http;

/** A URL SafeUrl checked, and the address it resolved to (the connection is pinned to it: no DNS rebinding). */
final readonly class SafeTarget
{
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public string $ip,
    ) {}

    /** curl's CURLOPT_RESOLVE entry: "host:port:address" (IPv6 in brackets). */
    public function resolveEntry(): string
    {
        return $this->host.':'.$this->port.':'.(str_contains($this->ip, ':') ? '['.$this->ip.']' : $this->ip);
    }
}
