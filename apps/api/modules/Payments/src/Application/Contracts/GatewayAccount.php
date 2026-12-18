<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

/** A seller's account with a gateway, decrypted for one call (never logged, never serialized into a job). */
final readonly class GatewayAccount
{
    /** @param array<string, string> $credentials */
    public function __construct(
        public string $id,
        public string $provider,
        public array $credentials,
        public string $webhookSecret,
    ) {}

    public function credential(string $key): string
    {
        return $this->credentials[$key] ?? '';
    }

    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'provider' => $this->provider];
    }
}
