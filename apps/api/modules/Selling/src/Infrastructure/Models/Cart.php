<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The in-chat cart of a conversation (#214): at most one open per conversation. `items` are the lines as chosen
 * (prices are read again from the catalogue at checkout); `address` is the delivery address when one was given.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string $contact_id
 * @property string $status open | checked_out | abandoned
 * @property string $origin agent | customer | reorder
 * @property list<array{id: string, product_id: string, variant_id: string|null, quantity: int}> $items
 * @property string|null $discount_code
 * @property array<string, string|null>|null $address
 * @property string $payment_method cod | prepaid
 * @property string|null $note
 * @property string|null $reorder_of
 * @property string|null $order_id
 * @property bool $stock_taken
 * @property Carbon|null $stock_returned_at
 * @property Carbon|null $checked_out_at
 * @property string|null $checked_out_by
 * @property string|null $form_id the order form it came from (#112): one form is one order; its `items` hold what was taken from the stock
 * @property Carbon|null $deposit_asked_at
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Cart extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const MAX_LINES = 30;

    protected $table = 'selling_carts';

    protected $fillable = ['conversation_id', 'contact_id', 'status', 'origin', 'items', 'discount_code', 'address', 'payment_method', 'note', 'reorder_of', 'order_id', 'stock_taken', 'stock_returned_at', 'checked_out_at', 'checked_out_by', 'created_by', 'form_id', 'deposit_asked_at'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'open', 'origin' => 'agent', 'items' => '[]', 'payment_method' => 'cod', 'stock_taken' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['items' => 'array', 'address' => 'array', 'stock_taken' => 'boolean', 'stock_returned_at' => 'datetime', 'checked_out_at' => 'datetime', 'deposit_asked_at' => 'datetime'];
    }
}
