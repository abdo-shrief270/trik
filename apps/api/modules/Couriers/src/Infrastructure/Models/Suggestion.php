<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The courier suggested for an order (#204) and what the seller chose; an override is logged with its reason.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $order_id
 * @property string|null $suggested_account_id
 * @property string|null $suggested_provider
 * @property string $basis area | governorate | overall | default | none
 * @property list<array<string, mixed>> $candidates
 * @property string|null $chosen_account_id
 * @property string|null $chosen_provider
 * @property bool|null $overridden
 * @property string|null $override_reason
 * @property string|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Suggestion extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'couriers_suggestions';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['candidates' => 'array', 'overridden' => 'boolean', 'decided_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'order_id' => $this->order_id,
            'suggested' => $this->suggested_provider === null ? null : ['account_id' => $this->suggested_account_id, 'provider' => $this->suggested_provider],
            'basis' => $this->basis,
            'candidates' => $this->candidates,
            'decision' => $this->decided_at === null ? null : [
                'account_id' => $this->chosen_account_id,
                'provider' => $this->chosen_provider,
                'overridden' => (bool) $this->overridden,
                'reason' => $this->override_reason,
                'decided_by' => $this->decided_by,
                'decided_at' => $this->decided_at->toIso8601String(),
            ],
        ];
    }
}
