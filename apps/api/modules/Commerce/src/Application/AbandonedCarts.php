<?php

declare(strict_types=1);

namespace Modules\Commerce\Application;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Carts left open (Automations' "cart abandoned" trigger, WP21): open carts with a phone whose last update from the
 * store is after `$after` and at or before `$until`, oldest first, on `commerce_carts_open_idx`. The caller keeps where
 * it got to (the last `updated_at`), so each cart is read about once.
 */
final class AbandonedCarts
{
    /**
     * @return list<array{id: string, phone: string, name: string|null, total: int|null, currency: string|null, url: string|null, updated_at: string}>
     */
    public function between(?DateTimeInterface $after, DateTimeInterface $until, int $limit = 500): array
    {
        $rows = DB::table('commerce_carts')->where('status', 'open')->whereNotNull('phone')
            ->when($after !== null, fn ($q) => $q->where('source_updated_at', '>', $after))
            ->where('source_updated_at', '<=', $until)
            ->orderBy('source_updated_at')->limit(max(1, min($limit, 1000)))
            ->get(['id', 'phone', 'name', 'total', 'currency', 'recovery_url', 'source_updated_at']);

        return array_values($rows->map(fn (object $r): array => [
            'id' => (string) $r->id, 'phone' => (string) $r->phone, 'name' => $r->name === null ? null : (string) $r->name,
            'total' => $r->total === null ? null : (int) $r->total, 'currency' => $r->currency === null ? null : (string) $r->currency,
            'url' => $r->recovery_url === null ? null : (string) $r->recovery_url, 'updated_at' => (string) $r->source_updated_at,
        ])->all());
    }

    /** Is the cart still open (not completed since it was found)? */
    public function isOpen(string $cartId): bool
    {
        return DB::table('commerce_carts')->where('id', $cartId)->where('status', 'open')->exists();
    }

    /** @return array{id: string, total: int|null, currency: string|null, url: string|null}|null */
    public function find(string $cartId): ?array
    {
        $r = DB::table('commerce_carts')->where('id', $cartId)->first(['id', 'total', 'currency', 'recovery_url']);

        return $r === null ? null : ['id' => (string) $r->id, 'total' => $r->total === null ? null : (int) $r->total,
            'currency' => $r->currency === null ? null : (string) $r->currency, 'url' => $r->recovery_url === null ? null : (string) $r->recovery_url];
    }

    /**
     * Dynamic segments (#124, Contacts' SegmentCompiler): the contact's phone has a cart still open, last updated by
     * the store in the last `$days` days and at least 15 minutes ago (a cart being filled now isn't abandoned). One set
     * of phones computed once per query (open carts only, on commerce_carts_open_idx); the phone is a binding-free
     * column name chosen by the caller.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function segmentCondition(int $days, string $phoneColumn, string $workspaceId): array
    {
        return ["coalesce({$phoneColumn} in (select k.phone from commerce_carts k where k.workspace_id = ?::uuid and k.status = 'open' and k.phone is not null"
            ." and k.source_updated_at >= now() - make_interval(days => ?) and k.source_updated_at <= now() - interval '15 minutes'), false)", [$workspaceId, $days]];
    }
}
