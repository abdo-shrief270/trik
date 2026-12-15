<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something the number health check told the workspace (#54): `tier_limit_near`, `quality_dropped`, `number_flagged`,
 * `number_restricted`, `name_declined`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $number_id
 * @property string $kind
 * @property array<string, mixed> $data
 * @property Carbon|null $created_at
 */
final class NumberAlert extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'whatsapp_number_alerts';

    protected $fillable = ['number_id', 'kind', 'data'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /** @return array{id: string, number_id: string, kind: string, data: array<string, mixed>, created_at: string|null} */
    public function toApi(): array
    {
        return ['id' => $this->id, 'number_id' => $this->number_id, 'kind' => $this->kind, 'data' => $this->data, 'created_at' => $this->created_at?->toIso8601String()];
    }
}
