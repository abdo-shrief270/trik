<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A store API key (#121). Only the SHA-256 of the key is kept; the prefix tells keys apart in the app.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $store_id
 * @property string $name
 * @property string $prefix
 * @property string $key_hash
 * @property list<string> $scopes
 * @property string|null $created_by
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon $created_at
 */
final class StoreApiKey extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'commerce_api_keys';

    protected $fillable = ['store_id', 'name', 'prefix', 'key_hash', 'scopes', 'created_by', 'last_used_at', 'expires_at', 'revoked_at'];

    protected $hidden = ['key_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['scopes' => 'array', 'last_used_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function live(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
