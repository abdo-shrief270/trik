<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Payments\Domain\DepositStatus;

/**
 * A deposit asked of a customer before a risky order is confirmed (#191, #192).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string $customer_phone
 * @property int $amount
 * @property string $currency
 * @property 'link'|'manual' $method
 * @property DepositStatus $status
 * @property string|null $gateway
 * @property string|null $reference
 * @property string|null $link_token_hash
 * @property string|null $link_url
 * @property string|null $account_id the seller's gateway account (#205), when the link is on it
 * @property string|null $link_id its payment link (payments_links)
 * @property string|null $instructions
 * @property string $language
 * @property Carbon|null $expires_at
 * @property Carbon|null $reminded_at
 * @property Carbon|null $paid_at
 * @property string|null $received_via
 * @property int|null $received_amount
 * @property string|null $received_by
 * @property string|null $proof_disk
 * @property string|null $proof_path
 * @property string|null $proof_mime
 * @property string|null $proof_media_id the proof on the media storage (#94); null for proofs kept before it
 * @property string|null $note
 * @property string|null $waived_by
 * @property string|null $waive_reason
 * @property string|null $requested_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Deposit extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'payments_deposits';

    protected $guarded = ['id', 'workspace_id'];

    protected $hidden = ['link_token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => DepositStatus::class,
            'amount' => 'integer',
            'received_amount' => 'integer',
            'expires_at' => 'datetime',
            'reminded_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /** @return array<string, mixed> */
    public function toApi(?string $message = null): array
    {
        $money = fn (?int $amount): ?array => $amount === null ? null : ['amount' => $amount, 'currency' => $this->currency];

        return array_filter([
            'id' => $this->id,
            'order_id' => $this->order_id,
            'amount' => $money($this->amount),
            'status' => $this->status->value,
            'method' => $this->method,
            'gateway' => $this->gateway,
            // the link only while it can still be paid
            'link_url' => $this->status === DepositStatus::Requested ? $this->link_url : null,
            'instructions' => $this->instructions,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'received_via' => $this->received_via,
            'received_amount' => $money($this->received_amount),
            'received_by' => $this->received_by,
            'has_proof' => $this->proof_path !== null,
            'note' => $this->note,
            'waived_by' => $this->waived_by,
            'waive_reason' => $this->waive_reason,
            'requested_by' => $this->requested_by,
            'message' => $message,
            'created_at' => $this->created_at?->toIso8601String(),
        ], fn (mixed $v, string $k): bool => $k !== 'message' || $v !== null, ARRAY_FILTER_USE_BOTH);
    }
}
