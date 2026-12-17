<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Developer\ApiKeySecret;
use App\Support\Http\Problem;
use Closure;
use Illuminate\Support\Facades\DB;
use Modules\Developer\Domain\Scope;
use Modules\Developer\Infrastructure\Models\ApiKey;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;
use Modules\Workspaces\Application\AuditLog;

/**
 * Developer keys (#286): `trk_dev_<8 hex>_<40>` (live) or `trk_test_…` (sandbox: nothing is sent or charged). Only the
 * SHA-256 is kept and the full key is returned once. Scopes per resource (Domain\Scope), each within what the member
 * creating the key may do themselves, and capped at what they can still do on every request (KeyCeiling); optional
 * IP allow-list, per-key requests a minute and monthly quota. Rotation
 * makes a new key and lets the old one work 24 more hours; revocation is immediate (and removes the REST hooks the key
 * made). Every change is in the workspace audit log. Call inside the workspace.
 */
final class ApiKeys
{
    public function __construct(private readonly AuditLog $audit, private readonly Webhooks $webhooks) {}

    /**
     * @param  array<string, mixed>  $data  name, scopes, mode, ip_allowlist, rate_limit_per_minute, monthly_quota, expires_at
     * @param  Closure(string): bool  $may  whether the member holds a workspace permission (the grant ceiling)
     * @return array{0: ApiKey, 1: string} the key row and the full key (shown once)
     */
    public function create(string $workspaceId, array $data, Closure $may, ?string $actorId): array
    {
        $scopes = $this->grantable(array_values(array_map('strval', (array) ($data['scopes'] ?? []))), $may);
        $mode = ($data['mode'] ?? 'live') === 'test' ? 'test' : 'live';
        [$row, $key] = DB::transaction(function () use ($data, $scopes, $mode, $actorId): array {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['developer-keys']);
            $working = ApiKey::query()->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->selectRaw('count(*) filter (where expires_at is null) as active, count(*) as working')->first();
            $limit = (int) config('developer.keys.per_workspace', 20);
            if ((int) $working?->getAttribute('active') >= $limit || (int) $working?->getAttribute('working') >= 2 * $limit) {
                throw Problem::conflict('key-limit', "This workspace has the most API keys it can have ({$limit}). Revoke one first.");
            }

            return $this->insert((string) $data['name'], $scopes, $mode, $data, $actorId);
        });
        $this->audit->workspace($workspaceId, 'developer.key_created', $actorId, null, ['key' => $row->prefix, 'mode' => $mode, 'scopes' => $scopes]);

        return [$row, $key];
    }

    /**
     * Name, scopes (within the member's own permissions), allow-list and limits.
     *
     * @param  array<string, mixed>  $data
     * @param  Closure(string): bool  $may
     */
    public function update(ApiKey $key, array $data, Closure $may, ?string $actorId): ApiKey
    {
        if (! $key->live()) {
            throw Problem::conflict('key-revoked', 'This key no longer works; create a new one.');
        }
        $changes = array_intersect_key($data, array_flip(['name', 'ip_allowlist', 'rate_limit_per_minute', 'monthly_quota']));
        if (array_key_exists('scopes', $data) && is_array($data['scopes'])) {
            $changes['scopes'] = $this->grantable(array_values(array_map('strval', $data['scopes'])), $may);
            // whoever sets the scopes answers for them from now on (KeyCeiling caps the key at what they can do)
            $changes['created_by'] = $actorId;
        }
        $key->update($changes);
        $this->audit->workspace($key->workspace_id, 'developer.key_updated', $actorId, null, ['key' => $key->prefix, 'changed' => array_keys($changes), 'scopes' => $key->scopes]);

        return $key;
    }

    /**
     * The new key has the old one's scopes, so the member rotating it must be able to grant them all (the grant
     * ceiling: rotating is how they would get the secret of a key someone with more permissions made); it becomes
     * theirs (KeyCeiling).
     *
     * @param  Closure(string): bool  $may
     * @return array{0: ApiKey, 1: string}
     */
    public function rotate(ApiKey $old, Closure $may, ?string $actorId): array
    {
        if (! $old->live()) {
            throw Problem::conflict('key-revoked', 'This key no longer works; create a new one.');
        }
        $this->grantable(array_values($old->scopes), $may);
        [$new, $key] = DB::transaction(function () use ($old, $actorId): array {
            // a key rotated before keeps its earlier end: rotating again never extends an old key's life
            $end = now()->addHours((int) config('developer.keys.rotation_overlap_hours', 24));
            $old->update(['expires_at' => $old->expires_at !== null && $old->expires_at->lt($end) ? $old->expires_at : $end]);

            return $this->insert($old->name, $old->scopes, $old->mode, [
                'ip_allowlist' => $old->ip_allowlist, 'rate_limit_per_minute' => $old->rate_limit_per_minute, 'monthly_quota' => $old->monthly_quota,
            ], $actorId);
        });
        // REST hooks made with the old key now belong to the new one (the integration keeps its subscriptions)
        WebhookSubscription::query()->where('key_id', $old->id)->update(['key_id' => $new->id]);
        $this->audit->workspace($old->workspace_id, 'developer.key_rotated', $actorId, null, ['key' => $old->prefix, 'new_key' => $new->prefix]);

        return [$new, $key];
    }

    /** Immediate: the key's next request is refused. The REST hooks it subscribed are removed with it. */
    public function revoke(ApiKey $key, ?string $actorId): void
    {
        if ($key->revoked_at !== null) {
            return;
        }
        $key->update(['revoked_at' => now()]);
        $removed = $this->webhooks->removeHooksOf($key->id);
        $this->audit->workspace($key->workspace_id, 'developer.key_revoked', $actorId, null, ['key' => $key->prefix, 'hooks_removed' => $removed]);
    }

    /** @return array<string, mixed> */
    public static function present(ApiKey $k, KeyUsage $usage): array
    {
        return [
            'id' => $k->id, 'name' => $k->name, 'prefix' => $k->prefix, 'mode' => $k->mode, 'scopes' => array_values($k->scopes),
            'ip_allowlist' => $k->ip_allowlist, 'rate_limit_per_minute' => $k->rate_limit_per_minute, 'monthly_quota' => $k->monthly_quota,
            'requests_this_month' => $usage->month($k->id),
            'created_at' => $k->created_at->toIso8601String(), 'last_used_at' => $k->last_used_at?->toIso8601String(),
            'expires_at' => $k->expires_at?->toIso8601String(), 'revoked_at' => $k->revoked_at?->toIso8601String(),
            'status' => $k->revoked_at !== null ? 'revoked' : ($k->expires_at !== null && ! $k->expires_at->isFuture() ? 'expired' : ($k->expires_at !== null ? 'rotating' : 'active')),
        ];
    }

    /**
     * @param  list<string>  $scopes
     * @param  Closure(string): bool  $may
     * @return list<string>
     */
    private function grantable(array $scopes, Closure $may): array
    {
        $unknown = array_values(array_diff($scopes, Scope::names()));
        if ($unknown !== []) {
            throw Problem::unprocessable('unknown-scope', 'Unknown scope: '.implode(', ', $unknown).'.', ['scopes' => $unknown]);
        }
        $denied = array_values(array_diff(Scope::normalise($scopes), Scope::within($scopes, $may)));
        if ($denied !== []) {
            throw Problem::forbidden('scope-not-allowed', 'You can only give a key what you can do yourself. Not allowed: '.implode(', ', $denied).'.');
        }

        return Scope::normalise($scopes);
    }

    /**
     * @param  list<string>  $scopes
     * @param  array<string, mixed>  $data
     * @return array{0: ApiKey, 1: string}
     */
    private function insert(string $name, array $scopes, string $mode, array $data, ?string $actorId): array
    {
        [$prefix, $key] = ApiKeySecret::generate($mode === 'test' ? 'trk_test' : 'trk_dev');
        $row = ApiKey::query()->create([
            'name' => $name, 'prefix' => $prefix, 'key_hash' => ApiKeySecret::hash($key), 'mode' => $mode, 'scopes' => $scopes,
            'ip_allowlist' => $data['ip_allowlist'] ?? null, 'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? null,
            'monthly_quota' => $data['monthly_quota'] ?? null, 'expires_at' => $data['expires_at'] ?? null, 'created_by' => $actorId,
        ]);

        return [$row, $key];
    }
}
