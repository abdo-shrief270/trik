<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\WhatsApp\Domain\Provider;

/**
 * One "connect a number" attempt through the provider's signup (#48, #330). Only the hash of its state token is kept.
 *
 * @property string $id
 * @property string $workspace_id
 * @property Provider $provider
 * @property string $state_hash
 * @property string $status pending | completed | failed
 * @property string|null $failure_code
 * @property string|null $number_id
 * @property string|null $started_by
 * @property Carbon $expires_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 */
final class Onboarding extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'whatsapp_onboardings';

    protected $fillable = ['provider', 'state_hash', 'status', 'failure_code', 'number_id', 'started_by', 'expires_at', 'completed_at'];

    protected $hidden = ['state_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['provider' => Provider::class, 'expires_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'provider' => $this->provider->value,
            'status' => $this->status,
            'failure_code' => $this->failure_code,
            'number_id' => $this->number_id,
            'expires_at' => $this->expires_at->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
