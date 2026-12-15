<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A template made or tracked in Trik (#52): a draft, or one submitted to the number's provider, whose status follows the
 * provider's webhooks.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $number_id
 * @property string $name
 * @property string $language
 * @property string $category utility | marketing | authentication
 * @property string $status draft | pending | approved | rejected | paused | disabled | flagged | in_appeal
 * @property list<array<string, mixed>> $components
 * @property string|null $provider_template_id
 * @property string|null $library_key
 * @property string|null $rejection_reason
 * @property Carbon|null $submitted_at
 * @property Carbon|null $status_changed_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ManagedTemplate extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'whatsapp_templates';

    protected $fillable = ['number_id', 'name', 'language', 'category', 'status', 'components', 'provider_template_id', 'library_key', 'rejection_reason', 'submitted_at', 'status_changed_at', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['components' => 'array', 'submitted_at' => 'datetime', 'status_changed_at' => 'datetime'];
    }
}
