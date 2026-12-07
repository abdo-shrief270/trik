<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A System Lab check (#438): journeys run in order, with a step-by-step report.
 *
 * @property string $id
 * @property string $environment_id
 * @property string $workspace_id
 * @property string $status queued, running, passed, failed
 * @property string $trigger manual, release, schedule
 * @property string|null $started_by
 * @property list<string> $journeys
 * @property array<string, mixed> $state
 * @property list<array{journey: string, label: string, status: string, started_at: string|null, finished_at: string|null, steps: list<array<string, mixed>>}> $results
 * @property int $ticks
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
final class LabCheck extends Model
{
    use HasUuids;
    use OnCatalog;

    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string PASSED = 'passed';

    public const string FAILED = 'failed';

    protected $table = 'platform_lab_checks';

    protected $fillable = ['environment_id', 'workspace_id', 'status', 'trigger', 'started_by', 'journeys', 'state', 'results', 'ticks', 'started_at', 'finished_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['journeys' => 'array', 'state' => 'array', 'results' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
