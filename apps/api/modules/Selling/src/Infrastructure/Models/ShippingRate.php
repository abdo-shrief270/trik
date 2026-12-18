<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A delivery rate (#122): everywhere (no governorate), a governorate, or one of its districts. Money in minor units.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $governorate ISO 3166-2:EG suffix
 * @property string|null $district a district code of the Addresses reference data
 * @property string|null $name
 * @property int $base_fee
 * @property int $included_grams
 * @property int $per_kg_fee
 * @property int|null $free_over
 * @property int $min_days
 * @property int $max_days
 * @property bool $active
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class ShippingRate extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'selling_shipping_rates';

    protected $fillable = ['governorate', 'district', 'name', 'base_fee', 'included_grams', 'per_kg_fee', 'free_over', 'min_days', 'max_days', 'active'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['base_fee' => 'integer', 'included_grams' => 'integer', 'per_kg_fee' => 'integer', 'free_over' => 'integer', 'min_days' => 'integer', 'max_days' => 'integer', 'active' => 'boolean'];
    }
}
