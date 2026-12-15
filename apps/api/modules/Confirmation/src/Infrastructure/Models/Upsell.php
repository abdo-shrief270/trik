<?php

declare(strict_types=1);

namespace Modules\Confirmation\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The add-on offered after the customer confirmed (#188), one per order.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $run_id
 * @property 'offered'|'accepted'|'declined'|'failed' $status
 * @property string $title
 * @property string|null $sku
 * @property int $price
 * @property string $currency
 * @property bool|null $store_synced
 * @property string|null $message_id
 * @property Carbon $offered_at
 * @property Carbon|null $decided_at
 */
final class Upsell extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'confirmation_upsells';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['price' => 'integer', 'store_synced' => 'boolean', 'offered_at' => 'datetime', 'decided_at' => 'datetime'];
    }
}
