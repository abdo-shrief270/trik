<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property string $stage_id
 * @property string $title
 * @property int $value
 * @property string $currency
 * @property string $status
 * @property string|null $owner_id
 * @property string|null $conversation_id
 * @property string|null $order_id
 * @property string|null $lost_reason_id
 * @property string|null $lost_note
 * @property Carbon|null $expected_close_on
 * @property Carbon $stage_entered_at
 * @property Carbon|null $closed_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Deal extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'contacts_deals';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['value' => 'integer', 'expected_close_on' => 'date', 'stage_entered_at' => 'datetime', 'closed_at' => 'datetime'];
    }
}
