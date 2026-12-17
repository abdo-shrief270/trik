<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A payment page on the seller's gateway account for an order (#215): the whole amount (`order`), the prepaid offer
 * with its discount (`prepaid`, #189), or a deposit (`deposit`, #191).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $account_id
 * @property string $provider
 * @property string $purpose order | prepaid | deposit
 * @property string|null $deposit_id
 * @property int $amount
 * @property int $discount
 * @property string $currency
 * @property string $status open | paid | failed | expired | cancelled | refunded
 * @property string|null $token_hash
 * @property string|null $reference
 * @property string|null $url
 * @property string|null $transaction_id
 * @property int|null $paid_amount
 * @property int $refunded_amount
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property string|null $sent_message_id
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class PaymentLink extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'payments_links';

    protected $guarded = ['id', 'workspace_id'];

    protected $hidden = ['token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['amount' => 'integer', 'discount' => 'integer', 'paid_amount' => 'integer', 'refunded_amount' => 'integer',
            'expires_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'account_id' => $this->account_id,
            'provider' => $this->provider,
            'purpose' => $this->purpose,
            'deposit_id' => $this->deposit_id,
            'amount' => $this->amount,
            'discount' => $this->discount,
            'currency' => $this->currency,
            'status' => $this->status,
            'url' => $this->status === 'open' ? $this->url : null,
            'transaction_id' => $this->transaction_id,
            'paid_amount' => $this->paid_amount,
            'refunded_amount' => $this->refunded_amount,
            'expires_at' => $this->expires_at->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'sent' => $this->sent_message_id !== null,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
