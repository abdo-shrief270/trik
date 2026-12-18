<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Contacts\BlockedNumbers;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use stdClass;

/** The block list (#72) for senders outside this module: one index lookup (workspace, phone). */
final class ContactBlockList implements BlockedNumbers
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function isBlocked(string $phoneDigits): bool
    {
        if (! $this->tenant->has() || $phoneDigits === '') {
            return false;
        }

        return $this->blockedAmong([$phoneDigits]) !== [];
    }

    public function blockedAmong(array $phoneDigits): array
    {
        $phoneDigits = array_values(array_unique(array_filter($phoneDigits, fn (string $p): bool => $p !== '')));
        if (! $this->tenant->has() || $phoneDigits === []) {
            return [];
        }

        // a merged contact's phone (#273) is blocked when the contact it was merged into is
        $rows = DB::select(
            'select c.phone from contacts_contacts c left join contacts_contacts t on t.id = c.merged_into_id'
            .' where c.workspace_id = ?::uuid and c.phone = any(?::text[])'
            .' and (case when c.merged_into_id is null then c.blocked_at else t.blocked_at end) is not null',
            [$this->tenant->require(), '{'.implode(',', array_filter($phoneDigits, fn (string $p): bool => ctype_digit($p))).'}'],
        );

        return array_values(array_map(fn (stdClass $r): string => (string) $r->phone, $rows));
    }
}
