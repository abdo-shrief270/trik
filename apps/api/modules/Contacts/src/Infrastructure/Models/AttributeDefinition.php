<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Domain\AttributeType;

/**
 * A custom contact attribute of the workspace (#73).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $key
 * @property string $label
 * @property AttributeType $type
 * @property list<string> $options
 * @property int $position
 */
final class AttributeDefinition extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'contacts_attributes';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['type' => AttributeType::class, 'options' => 'array', 'position' => 'integer'];
    }
}
