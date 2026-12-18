<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Channels\Domain\Channel;

/**
 * A Facebook Page (`messenger`), an Instagram professional account (`instagram`) or a website chat widget (`webchat`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property Channel $kind
 * @property string $external_id Page id, Instagram account id, or the widget's public key
 * @property string|null $page_id the Page an Instagram account sends through
 * @property string $name
 * @property string|null $username
 * @property array<string, string>|null $credentials encrypted at rest: `page_token`
 * @property array<string, mixed> $settings webchat: allowed_origins, chat_link_id, greeting, enabled
 * @property string $status active | disconnected
 * @property string|null $connected_by
 * @property Carbon|null $connected_at
 * @property Carbon|null $disconnected_at
 * @property Carbon|null $created_at
 */
final class Account extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'channels_accounts';

    protected $guarded = ['id', 'workspace_id'];

    protected $hidden = ['credentials'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => Channel::class,
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'connected_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    public function pageToken(): ?string
    {
        $token = $this->credentials['page_token'] ?? null;

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * The account's own ids on Meta (its messages are echoes, its comments the business's replies).
     *
     * @return list<string>
     */
    public function ownIds(): array
    {
        return array_values(array_unique(array_filter([$this->external_id, $this->page_id])));
    }

    /** @return list<string> */
    public function allowedOrigins(): array
    {
        $origins = $this->settings['allowed_origins'] ?? [];

        return is_array($origins) ? array_values(array_filter($origins, 'is_string')) : [];
    }
}
