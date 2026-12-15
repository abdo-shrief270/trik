<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A report emailed on a schedule (#227).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $report dashboard|funnel|agents|campaigns|costs
 * @property string $frequency weekly|monthly
 * @property list<string> $recipients user ids
 * @property bool $enabled
 * @property Carbon $next_run_at
 * @property Carbon|null $last_sent_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 */
final class ReportSchedule extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'analytics_report_schedules';

    protected $fillable = ['report', 'frequency', 'recipients', 'enabled', 'next_run_at', 'last_sent_at', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['recipients' => 'array', 'enabled' => 'boolean', 'next_run_at' => 'datetime', 'last_sent_at' => 'datetime'];
    }

    /** @return array<string, mixed> the `ReportSchedule` shape */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'report' => $this->report,
            'frequency' => $this->frequency,
            'recipients' => array_values($this->recipients),
            'enabled' => $this->enabled,
            'next_run_at' => $this->next_run_at->toIso8601String(),
            'last_sent_at' => $this->last_sent_at?->toIso8601String(),
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
