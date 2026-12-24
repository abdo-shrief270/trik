<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Domain\Provider;

/**
 * A seller's WhatsApp business number.
 *
 * @property string $id
 * @property string $workspace_id
 * @property Provider $provider
 * @property string $external_id phone_number_id (Meta) or channel id (360dialog)
 * @property string|null $waba_id
 * @property string|null $display_phone_number
 * @property string|null $verified_name
 * @property array<string, string> $credentials encrypted at rest
 * @property string $status
 * @property string|null $label
 * @property string|null $color
 * @property string|null $default_team_id
 * @property string|null $catalog_id the Meta commerce catalogue linked to the number's WABA (#66: product cards)
 * @property bool $is_test
 * @property Carbon|null $webhook_verified_at
 * @property string|null $quality_rating
 * @property string|null $messaging_tier
 * @property string|null $throughput_level
 * @property string|null $name_status
 * @property string|null $account_status
 * @property list<string> $policy_flags
 * @property Carbon|null $health_checked_at
 * @property string|null $health_error
 * @property Carbon|null $disconnected_at when the seller (or Trik) disconnected it; null while connected, and for one disconnected before v1.9.0
 * @property string|null $meta_app_id the seller's own Meta app its webhooks come from (MetaApp); null: Trik's app, or another provider
 * @property Carbon|null $own_app_verified_at the first delivery signed by that app that named this number
 * @property Carbon|null $own_app_token_expires_at when the access token of the seller's app ends; null: no end, or not known
 * @property Carbon|null $created_at
 */
final class WhatsAppNumber extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'whatsapp_numbers';

    protected $fillable = ['provider', 'external_id', 'waba_id', 'display_phone_number', 'verified_name', 'credentials', 'status', 'label', 'color', 'default_team_id', 'is_test'];

    protected $hidden = ['credentials'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'provider' => Provider::class,
            'credentials' => 'encrypted:array',
            'is_test' => 'boolean',
            'policy_flags' => 'array',
            'webhook_verified_at' => 'datetime',
            'health_checked_at' => 'datetime',
            'disconnected_at' => 'datetime',
            'own_app_verified_at' => 'datetime',
            'own_app_token_expires_at' => 'datetime',
        ];
    }

    public function toConnected(): ConnectedNumber
    {
        return new ConnectedNumber($this->id, $this->provider, $this->external_id, $this->waba_id, $this->credentials, (bool) $this->is_test);
    }

    public function webhookSecret(): ?string
    {
        return $this->credentials['webhook_secret'] ?? null;
    }

    /** Meta's access token; '' for another provider and a disconnected number. A key that can't read it throws UnreadableSecret. */
    public function accessToken(): string
    {
        return $this->credentials['access_token'] ?? '';
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider->value,
            'external_id' => $this->external_id,
            'waba_id' => $this->waba_id,
            'display_phone_number' => $this->display_phone_number,
            'verified_name' => $this->verified_name,
            'status' => $this->status,
            'label' => $this->label,
            'color' => $this->color,
            'default_team_id' => $this->default_team_id,
            'catalog_id' => $this->catalog_id,
            // a test number (#268): the Lab provider, nothing reaches WhatsApp
            'test' => (bool) $this->is_test,
            'webhook_verified_at' => $this->webhook_verified_at?->toIso8601String(),
            'health' => [
                'quality_rating' => $this->quality_rating,
                'messaging_tier' => $this->messaging_tier,
                'throughput_level' => $this->throughput_level,
                'name_status' => $this->name_status,
                'account_status' => $this->account_status,
                'policy_flags' => array_values((array) ($this->policy_flags ?? [])),
                'checked_at' => $this->health_checked_at?->toIso8601String(),
            ],
        ];
    }
}
