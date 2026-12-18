<?php

declare(strict_types=1);

namespace Modules\Profit\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A product's cost from a day on (#221).
 *
 * @property string $id
 * @property string $sku
 * @property int $cost
 * @property string $currency
 * @property Carbon $effective_from
 * @property string|null $note
 * @property string $source
 * @property string|null $created_by
 * @property Carbon $created_at
 */
final class ProductCost extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'profit_product_costs';

    protected $fillable = ['sku', 'cost', 'currency', 'effective_from', 'note', 'source', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cost' => 'integer', 'effective_from' => 'date', 'created_at' => 'datetime'];
    }
}
