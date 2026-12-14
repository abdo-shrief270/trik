<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Billing\Domain\PaymentStatus;

/**
 * One attempt to collect an invoice through a gateway.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $invoice_id
 * @property string $gateway
 * @property string $method checkout | saved
 * @property PaymentStatus $status
 * @property int $amount
 * @property string $currency
 * @property string|null $reference
 * @property string|null $checkout_url
 * @property string|null $failure_code
 * @property string|null $failure_message
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Payment extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'billing_payments';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => PaymentStatus::class, 'amount' => 'integer', 'completed_at' => 'datetime'];
    }
}
