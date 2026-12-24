<?php

declare(strict_types=1);

namespace Modules\Confirmation\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The code in a shopper's "Confirm on WhatsApp" message (ShopperCodes).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $code
 * @property string $source the store's platform, as on the order
 * @property string $external_id Orders' form of the store's order id
 * @property string $number_id the WhatsApp number the link opens
 * @property string $text_hash of the exact message Trik wrote
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon $created_at
 */
final class OrderCode extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'confirmation_order_codes';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
