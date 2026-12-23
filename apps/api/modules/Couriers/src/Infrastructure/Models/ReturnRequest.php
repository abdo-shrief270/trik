<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Couriers\Domain\ReturnStatus;

/**
 * A return or exchange request (#197): the reason and photos, the decision, the pickup, and the refund or exchange.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $contact_id
 * @property string|null $customer_phone the order's customer when it was asked (privacy requests find it by phone)
 * @property string $kind return | exchange
 * @property ReturnStatus $status
 * @property string $reason_code
 * @property string|null $reason
 * @property list<array{title: string, quantity: int}> $items
 * @property list<array{path: string, mime: string, size: int}> $photos
 * @property string|null $pickup_shipment_id
 * @property int|null $refund_amount
 * @property string|null $refund_method
 * @property string|null $refund_reference
 * @property string|null $exchange_order_id
 * @property string|null $decision_note
 * @property string|null $requested_by
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon|null $received_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ReturnRequest extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'couriers_returns';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => ReturnStatus::class, 'items' => 'array', 'photos' => 'array', 'refund_amount' => 'integer',
            'decided_at' => 'datetime', 'received_at' => 'datetime', 'resolved_at' => 'datetime'];
    }
}
