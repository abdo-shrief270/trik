<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StoreApi;

use App\Support\Developer\ApiKeySecret;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Commerce\Infrastructure\Models\StoreApiKey;
use Modules\Workspaces\Application\AuditLog;

/**
 * Store API keys (#121): `trk_live_<8 hex>_<40 random>`. Only the SHA-256 is kept (the key is random enough that a
 * plain hash can't be guessed back), the full key is returned once. Rotation makes a new key and lets the old one
 * work 24 more hours. Every change is in the workspace audit log. Call inside the workspace.
 */
final class StoreApiKeys
{
    public const SCOPES = ['orders:write', 'orders:read', 'products:write', 'customers:write', 'carts:write', 'pages:read', 'pages:write'];

    /**
     * What the pages inside the store let a key do that the app guards with permissions of their own: whoever gives a key these
     * scopes, by hand or by connecting the plugin, must hold them.
     */
    public const array PAGES_NEED = [
        'pages:read' => ['orders.orders.view', 'confirmation.settings.view'],
        'pages:write' => ['orders.orders.confirm', 'confirmation.settings.manage', 'whatsapp.numbers.manage'],
    ];

    public function __construct(private readonly AuditLog $audit) {}

    public static function hash(string $key): string
    {
        return ApiKeySecret::hash($key);
    }

    /** A plausible key, before any lookup (refuses junk cheaply). */
    public static function wellFormed(string $key): bool
    {
        return ApiKeySecret::wellFormed($key, 'trk_live');
    }

    /**
     * @param  list<string>  $scopes
     * @return array{0: StoreApiKey, 1: string} the key row and the full key (shown once)
     */
    public function create(Store $store, string $name, array $scopes, ?string $actorId): array
    {
        [$row, $key] = $this->insert($store, $name, $scopes, $actorId);
        // the audit log is on the catalog database: written after the shard's transaction, never inside it
        $this->audit->workspace($store->workspace_id, 'commerce.api_key_created', $actorId, null, ['store_id' => $store->id, 'key' => $row->prefix, 'scopes' => $row->scopes]);

        return [$row, $key];
    }

    /**
     * @param  list<string>  $scopes
     * @return array{0: StoreApiKey, 1: string}
     */
    private function insert(Store $store, string $name, array $scopes, ?string $actorId): array
    {
        return DB::transaction(function () use ($store, $name, $scopes, $actorId): array {
            // one creator at a time per store, so the limit holds under concurrent requests
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['commerce-api-keys:'.$store->id]);
            // A key replaced by a rotation (working for its last 24 hours) doesn't count toward the limit, so rotating at the
            // limit works; keys and replaced keys together stay under twice the limit, so rotations can't pile them up.
            $limit = (int) config('commerce.store_api.keys_per_store', 10);
            $counts = StoreApiKey::query()->where('store_id', $store->id)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->selectRaw('count(*) filter (where expires_at is null) as active, count(*) as working')->first();
            if ((int) $counts?->getAttribute('active') >= $limit) {
                throw Problem::conflict('key-limit', "This store has the most keys it can have ({$limit}). Revoke one first.");
            }
            if ((int) $counts?->getAttribute('working') >= 2 * $limit) {
                throw Problem::conflict('key-limit', 'Too many keys are still working for this store, counting replaced keys in their last 24 hours. Revoke one first.');
            }

            $prefix = 'trk_live_'.bin2hex(random_bytes(4));
            $key = $prefix.'_'.Str::random(40);
            $row = StoreApiKey::query()->create([
                'store_id' => $store->id, 'name' => $name, 'prefix' => $prefix, 'key_hash' => self::hash($key),
                'scopes' => array_values(array_intersect(self::SCOPES, $scopes)), 'created_by' => $actorId,
            ]);

            return [$row, $key];
        });
    }

    /** @return array{0: StoreApiKey, 1: string} */
    public function rotate(Store $store, StoreApiKey $old, ?string $actorId): array
    {
        if (! $old->live()) {
            throw Problem::conflict('key-revoked', 'This key no longer works; create a new one.');
        }

        [$new, $key] = DB::transaction(function () use ($store, $old, $actorId): array {
            // a key rotated before keeps its earlier end: rotating again never extends an old key's life
            $end = now()->addHours((int) config('commerce.store_api.rotation_overlap_hours', 24));
            $old->update(['expires_at' => $old->expires_at !== null && $old->expires_at->lt($end) ? $old->expires_at : $end]);

            return $this->insert($store, $old->name, $old->scopes, $actorId);
        });
        $this->audit->workspace($store->workspace_id, 'commerce.api_key_rotated', $actorId, null, ['store_id' => $store->id, 'key' => $old->prefix, 'new_key' => $new->prefix]);

        return [$new, $key];
    }

    public function revoke(Store $store, StoreApiKey $key, ?string $actorId): void
    {
        if ($key->revoked_at !== null) {
            return;
        }
        $key->update(['revoked_at' => now()]);
        $this->audit->workspace($store->workspace_id, 'commerce.api_key_revoked', $actorId, null, ['store_id' => $store->id, 'key' => $key->prefix]);
    }

    /** @return array<string, mixed> */
    public static function present(StoreApiKey $k): array
    {
        return [
            'id' => $k->id, 'name' => $k->name, 'prefix' => $k->prefix, 'scopes' => array_values($k->scopes),
            'created_at' => $k->created_at->toIso8601String(), 'last_used_at' => $k->last_used_at?->toIso8601String(),
            'expires_at' => $k->expires_at?->toIso8601String(), 'revoked_at' => $k->revoked_at?->toIso8601String(),
        ];
    }
}
