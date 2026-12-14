<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A saved card or wallet: the gateway's token (encrypted at rest), never a card number.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $gateway
 * @property string $token encrypted at rest
 * @property string|null $brand
 * @property string|null $last4
 * @property string|null $expires
 * @property bool $is_default
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class PaymentMethod extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'billing_payment_methods';

    protected $guarded = ['workspace_id'];

    protected $hidden = ['token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['token' => 'encrypted', 'is_default' => 'boolean'];
    }
}
