<?php

declare(strict_types=1);

namespace Modules\Automations\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A published definition, never changed (#252).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $automation_id
 * @property int $version
 * @property string $trigger_type
 * @property array<string, mixed> $definition
 * @property bool $publisher_pii the publisher could see phones: only then does a webhook step carry the phone
 * @property string|null $published_by
 * @property Carbon|null $created_at
 */
final class AutomationVersion extends Model
{
    use BelongsToWorkspace;

    public const UPDATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'automations_versions';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['definition' => 'array', 'publisher_pii' => 'boolean', 'version' => 'integer'];
    }
}
