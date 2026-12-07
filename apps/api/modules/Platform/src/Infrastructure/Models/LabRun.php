<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Models;

use App\Support\Sharding\OnCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Platform\Domain\LabRunStatus;
use Modules\Platform\Domain\LabScenario;

/**
 * One synthetic delivery of the System Lab (ADR 0014).
 *
 * @property string $id
 * @property string $environment_id
 * @property string $workspace_id
 * @property string|null $check_id the check that sent it (journeys), if any
 * @property LabScenario $scenario
 * @property LabRunStatus $status
 * @property string|null $started_by
 * @property array{method: string, path: string, headers: array<string, string>, body: string}|null $request what was sent, secrets left out
 * @property array{status: int, body: mixed, ms: int}|null $response
 * @property array<string, string> $refs ids the trace follows (message id, delivery id, order id…)
 * @property string|null $error
 * @property Carbon|null $sent_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
final class LabRun extends Model
{
    use HasUuids;
    use OnCatalog;

    protected $table = 'platform_lab_runs';

    protected $fillable = ['environment_id', 'workspace_id', 'check_id', 'scenario', 'status', 'started_by', 'request', 'response', 'refs', 'error', 'sent_at', 'finished_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scenario' => LabScenario::class,
            'status' => LabRunStatus::class,
            'request' => 'array',
            'response' => 'array',
            'refs' => 'array',
            'sent_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
