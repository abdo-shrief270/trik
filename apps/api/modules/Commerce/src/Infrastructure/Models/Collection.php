<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A named, ordered group of products (built-in or synced) to send as one list (#213). Its products are in
 * commerce_collection_products.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string|null $description
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Collection extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'commerce_collections';

    protected $fillable = ['name', 'description', 'created_by'];
}
