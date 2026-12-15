<?php

declare(strict_types=1);

namespace Modules\Channels\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The website chat button (#139), one per workspace.
 *
 * @property string $workspace_id
 * @property string $key
 * @property string $chat_link_id
 * @property bool $enabled
 * @property string $position right | left
 * @property string $colour green | dark | light
 * @property array{ar?: string|null, en?: string|null} $greeting
 * @property string $language auto | ar | en
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class WebsiteButton extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $primaryKey = 'workspace_id';

    protected $keyType = 'string';

    protected $table = 'channels_website_buttons';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['greeting' => 'array', 'enabled' => 'boolean'];
    }
}
