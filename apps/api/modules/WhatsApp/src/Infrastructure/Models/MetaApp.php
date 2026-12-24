<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A seller's own Meta app (OwnMetaApp): its numbers' webhooks come to the address with this row's id, signed with this
 * app's secret. One row per app and workspace; gone with its last number.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $app_id Meta's id of the app
 * @property array<string, string> $credentials app_secret and verify_token, encrypted at rest
 * @property string $callback_mode automatic (Trik set the address at Meta) or manual (the seller pastes it)
 * @property string|null $callback_error why it is manual: a code of OwnMetaApp
 * @property Carbon|null $callback_confirmed_at when Meta's handshake was last answered at this address
 * @property Carbon|null $created_at
 */
final class MetaApp extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'whatsapp_meta_apps';

    protected $fillable = ['app_id', 'credentials', 'callback_mode', 'callback_error'];

    protected $hidden = ['credentials'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'callback_confirmed_at' => 'datetime'];
    }

    public function appSecret(): string
    {
        return $this->credentials['app_secret'] ?? '';
    }

    public function verifyToken(): string
    {
        return $this->credentials['verify_token'] ?? '';
    }
}
