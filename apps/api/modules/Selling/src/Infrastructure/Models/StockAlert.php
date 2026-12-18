<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A customer waiting for a product (or one of its variants) to be back in stock (#199). `consent_source`: the customer
 * tapped "Notify me" (customer_tap) or asked an agent, who recorded it (agent, `recorded_by`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $product_id
 * @property string|null $variant_id
 * @property string $contact_id
 * @property string $status waiting | notified | cancelled | expired
 * @property string $consent_source customer_tap | agent
 * @property Carbon $consented_at
 * @property string|null $recorded_by
 * @property Carbon $expires_at
 * @property Carbon|null $notified_at
 * @property string|null $message_id
 * @property string|null $outcome
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class StockAlert extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'selling_stock_alerts';

    protected $fillable = ['product_id', 'variant_id', 'contact_id', 'status', 'consent_source', 'consented_at', 'recorded_by', 'expires_at', 'notified_at', 'message_id', 'outcome'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['consented_at' => 'datetime', 'expires_at' => 'datetime', 'notified_at' => 'datetime'];
    }
}
