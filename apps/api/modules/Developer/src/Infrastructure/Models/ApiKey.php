<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A developer key (#286). Only the SHA-256 of the key is kept; the prefix tells keys apart.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $prefix
 * @property string $key_hash
 * @property string $mode live | test
 * @property list<string> $scopes
 * @property list<string>|null $ip_allowlist
 * @property int|null $rate_limit_per_minute
 * @property int|null $monthly_quota
 * @property string|null $created_by
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
final class ApiKey extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'developer_api_keys';

    protected $fillable = ['name', 'prefix', 'key_hash', 'mode', 'scopes', 'ip_allowlist', 'rate_limit_per_minute', 'monthly_quota', 'created_by', 'last_used_at', 'last_used_ip', 'expires_at', 'revoked_at'];

    protected $hidden = ['key_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scopes' => 'array', 'ip_allowlist' => 'array', 'rate_limit_per_minute' => 'integer', 'monthly_quota' => 'integer',
            'last_used_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'created_at' => 'datetime',
        ];
    }

    public function live(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function sandbox(): bool
    {
        return $this->mode === 'test';
    }
}
