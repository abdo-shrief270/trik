<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The workspace's message budget (#136), in millionths of a USD.
 *
 * @property string $workspace_id
 * @property int|null $monthly_micros
 * @property array<string, int> $categories
 * @property bool $hard_stop_marketing
 * @property array<string, mixed> $alerted
 * @property string|null $updated_by
 * @property Carbon|null $updated_at
 */
final class Budget extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $table = 'message_costs_budgets';

    protected $primaryKey = 'workspace_id';

    protected $keyType = 'string';

    protected $fillable = ['monthly_micros', 'categories', 'hard_stop_marketing', 'alerted', 'updated_by'];

    protected $attributes = ['categories' => '{}', 'alerted' => '{}', 'hard_stop_marketing' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['monthly_micros' => 'integer', 'categories' => 'array', 'alerted' => 'array', 'hard_stop_marketing' => 'boolean'];
    }
}
