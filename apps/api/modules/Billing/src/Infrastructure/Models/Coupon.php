<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A partner or promotion code (#292), on the catalog.
 *
 * @property string $id
 * @property string $code
 * @property string $kind percent | fixed
 * @property int $value
 * @property string|null $currency a fixed code's currency (null: a percent code; a fixed code without one is EGP)
 * @property string $duration once | repeating | forever
 * @property int|null $duration_months
 * @property list<string>|null $plans
 * @property string|null $partner
 * @property Carbon|null $expires_at
 * @property int|null $max_uses
 * @property int $used_count
 * @property bool $active
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Coupon extends Model
{
    use HasUuids;
    use OnCatalog;

    protected $table = 'billing_coupons';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value' => 'integer', 'duration_months' => 'integer', 'plans' => 'array', 'expires_at' => 'datetime',
            'max_uses' => 'integer', 'used_count' => 'integer', 'active' => 'boolean',
        ];
    }
}
