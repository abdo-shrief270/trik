<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Encryption\UnreadableSecret;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Payments\Application\Contracts\GatewayAccount;

/**
 * A seller's account with a payment gateway (#205, ADR 0005). Credentials and the webhook secret are encrypted at rest (#362).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $provider
 * @property string $label
 * @property array<string, string>|null $credentials
 * @property string|null $webhook_secret
 * @property string $status active | disconnected
 * @property bool $is_default
 * @property string|null $last_error
 * @property string|null $connected_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Account extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'payments_accounts';

    protected $guarded = ['id', 'workspace_id'];

    protected $hidden = ['credentials', 'webhook_secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'webhook_secret' => 'encrypted', 'is_default' => 'boolean'];
    }

    /**
     * What a provider gets on each call.
     *
     * @throws UnreadableSecret when no key reads the credentials or the secret
     */
    public function toAccount(): GatewayAccount
    {
        $credentials = array_map(fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $this->credentials ?? []);

        return new GatewayAccount($this->id, $this->provider, $credentials, (string) $this->webhook_secret);
    }

    public function webhookUrl(): string
    {
        return rtrim((string) config('app.url'), '/')."/webhooks/payments/{$this->provider}/{$this->id}";
    }

    /** @return array<string, mixed> never the credentials or the secret */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'label' => $this->label,
            'status' => $this->status,
            'is_default' => $this->is_default,
            'last_error' => $this->last_error,
            'webhook_url' => $this->webhookUrl(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
