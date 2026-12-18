<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A product: synced from a store (`source` store, read-only here) or from the built-in catalogue (#119, `source`
 * builtin, no store). Money in minor units; `stock` null means not tracked.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $store_id
 * @property string $source store | builtin
 * @property string $external_id the store's id; a built-in product's own id
 * @property string $title
 * @property string|null $description
 * @property string $status active | draft | archived | deleted
 * @property string|null $sku
 * @property int|null $price
 * @property string|null $currency
 * @property int|null $stock
 * @property int|null $weight_grams
 * @property string|null $image_url
 * @property string|null $media_id
 * @property string|null $url
 * @property list<array<string, mixed>> $variants [{external_id, title, sku, price, stock}]
 * @property string|null $created_by
 * @property Carbon $source_updated_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Product extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'commerce_products';

    protected $fillable = ['store_id', 'source', 'external_id', 'title', 'description', 'status', 'sku', 'price', 'currency', 'stock', 'weight_grams', 'image_url', 'media_id', 'url', 'variants', 'created_by', 'source_updated_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'stock' => 'integer',
            'weight_grams' => 'integer',
            'variants' => 'array',
            'source_updated_at' => 'datetime',
        ];
    }

    public function isBuiltIn(): bool
    {
        return $this->source === 'builtin';
    }
}
