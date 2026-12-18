<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

/**
 * The seller's own account with a courier (#202), as a provider sees it on each call: providers stay stateless (Octane),
 * the account's decrypted credentials come in with every request and are never kept.
 */
final readonly class CourierAccount
{
    /** @param array<string, string> $credentials */
    public function __construct(
        public string $id,
        public string $provider,
        public array $credentials,
        public ?string $webhookSecret = null,
    ) {}

    public function credential(string $key): string
    {
        return $this->credentials[$key] ?? '';
    }
}
