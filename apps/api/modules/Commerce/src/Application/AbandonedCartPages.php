<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Open carts with a phone, read in pages for Automations' "cart abandoned" trigger (review follow-up): keyset on
 * (last update from the store, id), so carts that share an update time at a page boundary are never skipped (a cursor
 * on the time alone, `>` the last one, passed over the rest of a batch saved in one go). Read only; on
 * `commerce_carts_open_idx`. The cursor is the last row's `updated_at` (as the database wrote it, microseconds kept)
 * and `id`.
 */
final class AbandonedCartPages
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  array{updated_at: string, id: string}|null  $cursor  where the last page ended (exclusive)
     * @param  DateTimeInterface|null  $after  without a cursor: only carts updated after this
     * @return list<array{id: string, phone: string, name: string|null, total: int|null, currency: string|null, url: string|null, updated_at: string}>
     */
    public function page(?array $cursor, ?DateTimeInterface $after, DateTimeInterface $until, int $limit = 500): array
    {
        // the workspace named, not left to row-level security alone
        $rows = DB::table('commerce_carts')->where('workspace_id', $this->tenant->require())->where('status', 'open')->whereNotNull('phone')
            ->when($cursor !== null, fn ($q) => $q->whereRaw('(source_updated_at, id) > (?::timestamptz, ?::uuid)', [$cursor['updated_at'] ?? '', $cursor['id'] ?? '']))
            ->when($cursor === null && $after !== null, fn ($q) => $q->where('source_updated_at', '>', $after))
            ->where('source_updated_at', '<=', $until)
            ->orderBy('source_updated_at')->orderBy('id')->limit(max(1, min($limit, 1000)))
            ->get(['id', 'phone', 'name', 'total', 'currency', 'recovery_url', 'source_updated_at']);

        return array_values($rows->map(fn (object $r): array => [
            'id' => (string) $r->id, 'phone' => (string) $r->phone, 'name' => $r->name === null ? null : (string) $r->name,
            'total' => $r->total === null ? null : (int) $r->total, 'currency' => $r->currency === null ? null : (string) $r->currency,
            'url' => $r->recovery_url === null ? null : (string) $r->recovery_url, 'updated_at' => (string) $r->source_updated_at,
        ])->all());
    }
}
