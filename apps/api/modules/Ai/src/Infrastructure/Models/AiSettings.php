<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Ai\Domain\Tone;

/**
 * The agent's persona, rules and budget (#263, #261, #259).
 *
 * @property string $workspace_id
 * @property bool $agent_enabled
 * @property string|null $brand_name
 * @property Tone $tone
 * @property array<string, string|null> $greeting {"ar": …, "en": …}
 * @property array<string, string|null> $handoff_message {"ar": …, "en": …}
 * @property string $reply_language match, ar, en
 * @property string $dialect match, egyptian, gulf, levantine, msa
 * @property string|null $instructions
 * @property list<string> $escalation_topics
 * @property list<string> $allowed_actions
 * @property bool $use_catalog
 * @property string|null $handoff_team_id
 * @property int $max_turns
 * @property int|null $monthly_budget_micros
 * @property string|null $updated_by
 * @property Carbon|null $updated_at
 */
final class AiSettings extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    public $incrementing = false;

    protected $table = 'ai_settings';

    protected $primaryKey = 'workspace_id';

    protected $keyType = 'string';

    protected $guarded = ['workspace_id'];

    protected $attributes = [
        'agent_enabled' => false, 'tone' => 'friendly', 'greeting' => '{}', 'handoff_message' => '{}', 'reply_language' => 'match',
        'dialect' => 'match', 'escalation_topics' => '[]', 'allowed_actions' => '["order_status","products"]', 'use_catalog' => true, 'max_turns' => 12,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'agent_enabled' => 'boolean', 'tone' => Tone::class, 'greeting' => 'array', 'handoff_message' => 'array',
            'escalation_topics' => 'array', 'allowed_actions' => 'array', 'use_catalog' => 'boolean', 'max_turns' => 'integer',
            'monthly_budget_micros' => 'integer',
        ];
    }

    /** The workspace's settings, or the defaults (not saved). */
    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    public function allows(string $action): bool
    {
        return in_array($action, $this->allowed_actions, true);
    }
}
