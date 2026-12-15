<?php

declare(strict_types=1);

namespace App\Support\Http;

/** Fixed answers (tests, the System Lab): host => addresses, `*` for any other host. Never touches DNS. */
final class StaticHostResolver implements HostResolver
{
    /** @param array<string, list<string>> $answers */
    public function __construct(private readonly array $answers) {}

    public function resolve(string $host): array
    {
        return $this->answers[strtolower($host)] ?? $this->answers['*'] ?? [];
    }
}
