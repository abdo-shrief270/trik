<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A connected ad account (#222). Its tokens are encrypted with APP_KEY (EncryptedColumns) and never leave the API.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $platform
 * @property string $external_id
 * @property string $name
 * @property string $currency
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property Carbon|null $token_expires_at
 * @property string $status
 * @property Carbon|null $last_synced_at
 * @property string|null $last_error
 * @property Carbon|null $last_error_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 */
final class AdAccount extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'profit_ad_accounts';

    protected $fillable = ['platform', 'external_id', 'name', 'currency', 'access_token', 'refresh_token', 'token_expires_at', 'status', 'last_synced_at', 'last_error', 'last_error_at', 'created_by'];

    protected $hidden = ['access_token', 'refresh_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_error_at' => 'datetime',
        ];
    }
}
