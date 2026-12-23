<?php

declare(strict_types=1);

namespace Modules\Campaigns\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Campaigns\Domain\CampaignStatus;

/**
 * One campaign (#123). Its id is also its broadcast id in WhatsApp.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $number_id
 * @property string $template_name
 * @property string $template_language
 * @property string $template_category
 * @property list<array<string, mixed>> $template_components
 * @property CampaignStatus $status
 * @property Carbon|null $schedule_at
 * @property bool $deferred_for_quiet_hours
 * @property int|null $audience_count
 * @property string|null $segment_id the audience's dynamic segment (#124), null: every contact the consent rules allow
 * @property int $part parts queued so far (0 before the start)
 * @property int|null $parts_estimated
 * @property int $remaining_count recipients frozen at the start, not queued yet (the next parts)
 * @property Carbon|null $next_part_at
 * @property Carbon|null $remaining_cancelled_at
 * @property bool $deferred_for_daily_limit
 * @property array{purpose: string, after: string|null, count: int, done: bool, at?: string}|null $prepare_state a start writing its audience in steps (#554)
 * @property int $skipped_count recipients frozen at the start, left out of a later part (consent re-checked)
 * @property bool $part_filling the current part is queued a chunk per transaction and has more to queue today
 * @property array{code: string, detail: string}|null $failure
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $failed_at
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Campaign extends Model
{
    use BelongsToWorkspace;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'campaigns_campaigns';

    protected $guarded = ['workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => CampaignStatus::class,
            'template_components' => 'array',
            'failure' => 'array',
            'deferred_for_quiet_hours' => 'boolean',
            'audience_count' => 'integer',
            'part' => 'integer',
            'parts_estimated' => 'integer',
            'remaining_count' => 'integer',
            'next_part_at' => 'datetime',
            'remaining_cancelled_at' => 'datetime',
            'deferred_for_daily_limit' => 'boolean',
            'prepare_state' => 'array',
            'skipped_count' => 'integer',
            'part_filling' => 'boolean',
            'schedule_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }
}
