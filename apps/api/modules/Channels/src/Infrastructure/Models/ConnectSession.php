<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Connecting Pages and Instagram accounts through Facebook Login for Business.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $state_hash sha256 of the state sent to Meta
 * @property string $status pending | authorized | done | failed
 * @property string|null $user_token encrypted at rest
 * @property list<array{id: string, name: string, instagram: array{id: string, username: string|null}|null}> $pages
 * @property string|null $failure_code
 * @property string|null $created_by
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 */
final class ConnectSession extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'channels_connect_sessions';

    protected $guarded = ['id', 'workspace_id'];

    protected $hidden = ['user_token', 'state_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['user_token' => 'encrypted', 'pages' => 'array', 'expires_at' => 'datetime'];
    }
}
