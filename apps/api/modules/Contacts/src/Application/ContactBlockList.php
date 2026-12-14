<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Tenancy\TenantContext;
use Modules\Contacts\Infrastructure\Models\Contact;

/** The block list (#72) for senders outside this module: one index lookup (workspace, phone). */
final class ContactBlockList implements BlockedNumbers
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function isBlocked(string $phoneDigits): bool
    {
        if (! $this->tenant->has() || $phoneDigits === '') {
            return false;
        }

        return Contact::query()->where('phone', $phoneDigits)->whereNotNull('blocked_at')->exists();
    }

    public function blockedAmong(array $phoneDigits): array
    {
        $phoneDigits = array_values(array_unique(array_filter($phoneDigits, fn (string $p): bool => $p !== '')));
        if (! $this->tenant->has() || $phoneDigits === []) {
            return [];
        }

        return array_values(array_map(fn (mixed $p): string => (string) $p,
            Contact::query()->whereIn('phone', $phoneDigits)->whereNotNull('blocked_at')->pluck('phone')->all()));
    }
}
