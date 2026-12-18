<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Selling\Domain\DiscountKind;

/**
 * A coupon (with a code) or an automatic discount (no code) (#216). Money in minor units.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $code upper case
 * @property string $name
 * @property DiscountKind $kind
 * @property int $value percent (1–100) or minor units
 * @property int|null $max_discount
 * @property int $min_subtotal
 * @property int|null $usage_limit
 * @property int|null $per_customer_limit
 * @property int $used_count
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $active
 * @property Carbon|null $archived_at
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Discount extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'selling_discounts';

    protected $fillable = ['code', 'name', 'kind', 'value', 'max_discount', 'min_subtotal', 'usage_limit', 'per_customer_limit', 'starts_at', 'ends_at', 'active', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => DiscountKind::class, 'value' => 'integer', 'max_discount' => 'integer', 'min_subtotal' => 'integer', 'usage_limit' => 'integer',
            'per_customer_limit' => 'integer', 'used_count' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'active' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }
}
