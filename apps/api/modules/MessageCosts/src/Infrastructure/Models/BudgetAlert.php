<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A budget alert sent (#136): once per workspace, month, scope (`total` or a category) and level.
 *
 * @property string $id
 * @property string $workspace_id
 * @property Carbon $month
 * @property string $scope
 * @property int $level
 * @property int $spent_micros
 * @property int $limit_micros
 * @property Carbon $created_at
 */
final class BudgetAlert extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'message_costs_alerts';

    protected $fillable = ['month', 'scope', 'level', 'spent_micros', 'limit_micros'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['month' => 'date', 'level' => 'integer', 'spent_micros' => 'integer', 'limit_micros' => 'integer', 'created_at' => 'datetime'];
    }
}
