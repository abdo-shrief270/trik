<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A tracked chat link (#139, #243).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $code
 * @property string $name
 * @property string $number_id
 * @property array{ar?: string|null, en?: string|null} $message
 * @property string|null $source
 * @property array{source?: string|null, medium?: string|null, campaign?: string|null} $utm
 * @property string|null $campaign_id
 * @property bool $active
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ChatLink extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'channels_chat_links';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['message' => 'array', 'utm' => 'array', 'active' => 'boolean'];
    }
}
