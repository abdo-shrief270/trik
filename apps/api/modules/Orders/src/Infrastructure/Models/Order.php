<?php

declare(strict_types=1);

namespace Modules\Orders\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Addresses\Application\AddressNormaliser;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\NextAction;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Factories\OrderFactory;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property OrderSource $source
 * @property string|null $external_id
 * @property string $number
 * @property OrderStatus $status
 * @property string $payment_method
 * @property string $currency
 * @property int $subtotal
 * @property int $shipping
 * @property int $discount
 * @property int $total
 * @property int $cod_amount
 * @property string|null $customer_name
 * @property string $customer_phone
 * @property array<string, mixed> $address
 * @property bool $address_needs_fix
 * @property Carbon|null $address_fixed_at
 * @property int|null $address_confidence
 * @property array<string, mixed>|null $address_check
 * @property string|null $courier
 * @property string|null $tracking_number
 * @property string|null $tracking_url
 * @property string|null $note
 * @property Carbon $placed_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $shipped_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $returned_at
 * @property string|null $owner_id
 * @property string|null $branch_id the branch it is routed to (#291)
 * @property Carbon|null $needs_call_at
 * @property string|null $needs_call_reason
 * @property int|null $risk_score
 * @property string|null $stage
 * @property string|null $conversation_id
 * @property Carbon|null $items_edited_at
 * @property Carbon|null $items_synced_at the store has the changed items
 * @property array{lines: list<array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}>, shipping: int}|null $items_base the store's own, until it has the change
 * @property Carbon|null $stock_accepted_at a person sold it knowing its stock is short (#199)
 * @property DeliveryStatus|null $delivery_status
 * @property Carbon|null $delivery_status_at
 * @property Carbon|null $held_at
 * @property string|null $hold_reason
 * @property 'requested'|'paid'|'waived'|null $deposit_status
 * @property int|null $deposit_due
 * @property int|null $deposit_paid
 * @property int|null $amount_paid what the customer has paid so far (paidSoFar())
 * @property int|null $paid_discount given for paying online; the store doesn't know about it
 * @property int|null $store_paid what a prepaid order had paid when its items were changed
 * @property list<string>|null $checks
 * @property 'deposit'|'call'|'hold'|null $risk_action
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Order extends Model
{
    use BelongsToWorkspace;

    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'orders_orders';

    // stage is computed by the database
    protected $guarded = ['id', 'workspace_id', 'stage'];

    /** The database defaults, so a freshly created model has them too. */
    protected $attributes = ['address_needs_fix' => false, 'address' => '{}'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source' => OrderSource::class,
            'status' => OrderStatus::class,
            'subtotal' => 'integer',
            'shipping' => 'integer',
            'discount' => 'integer',
            'total' => 'integer',
            'cod_amount' => 'integer',
            'address' => 'array',
            'address_needs_fix' => 'boolean',
            'address_fixed_at' => 'datetime',
            'address_confidence' => 'integer',
            'address_check' => 'array',
            'placed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'returned_at' => 'datetime',
            'needs_call_at' => 'datetime',
            'risk_score' => 'integer',
            'items_edited_at' => 'datetime',
            'stock_accepted_at' => 'datetime',
            'delivery_status' => DeliveryStatus::class,
            'delivery_status_at' => 'datetime',
            'held_at' => 'datetime',
            'deposit_due' => 'integer',
            'deposit_paid' => 'integer',
            'amount_paid' => 'integer',
            'paid_discount' => 'integer',
            'store_paid' => 'integer',
            'items_synced_at' => 'datetime',
            'items_base' => 'array',
            'checks' => 'array',
        ];
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('position');
    }

    public function deliveryAddress(): Address
    {
        return Address::fromArray($this->address);
    }

    public function nextAction(): ?NextAction
    {
        // an address a person (or the customer, in chat) fixed is not second-guessed by its score
        $confidence = $this->address_fixed_at === null ? $this->address_confidence : null;

        return NextAction::for($this->status, $this->deliveryAddress(), $this->address_needs_fix, $confidence, AddressNormaliser::lowBelow());
    }

    /** A deposit was asked and is neither paid nor waived (#191): the order can't be confirmed yet. */
    public function depositOutstanding(): bool
    {
        return $this->deposit_status === 'requested';
    }

    /** What the customer has paid: deposits and payment links (orders from before `amount_paid`: the deposit). */
    public function paidSoFar(): int
    {
        return $this->amount_paid ?? ($this->deposit_status === 'paid' ? (int) $this->deposit_paid : 0);
    }

    /** Items a person changed in Trik that the store doesn't have yet: its updates don't replace them. */
    public function itemsAwaitStore(): bool
    {
        return $this->items_edited_at !== null && $this->items_synced_at === null;
    }

    protected static function newFactory(): OrderFactory
    {
        return OrderFactory::new();
    }
}
