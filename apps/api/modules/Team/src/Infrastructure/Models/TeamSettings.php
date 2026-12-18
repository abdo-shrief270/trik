<?php

declare(strict_types=1);

namespace Modules\Team\Infrastructure\Models;

use App\Support\Cache\Generational;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Team\Domain\AssignmentStrategy;
use Modules\Team\Domain\Closures;
use Modules\Team\Domain\WeeklyHours;

/**
 * The inbox's working rules for a workspace. A missing row means the defaults: no business hours (always open),
 * no automatic assignment, auto-away after 10 minutes, no welcome or away message, no response targets.
 *
 * @property string $workspace_id
 * @property bool $hours_enabled
 * @property array<string, mixed> $hours
 * @property list<array<string, mixed>> $closures
 * @property string $assignment_strategy
 * @property bool $reassign_offline
 * @property bool $reassign_manual
 * @property int|null $default_capacity open conversations an agent without their own capacity may have (null = no limit)
 * @property int|null $auto_away_minutes
 * @property bool $welcome_enabled
 * @property array<string, string|null> $welcome_text
 * @property bool $away_enabled
 * @property array<string, string|null> $away_text
 * @property int $auto_message_cooldown_hours
 * @property int|null $first_response_minutes
 * @property int|null $next_response_minutes
 * @property bool $response_business_hours
 */
final class TeamSettings extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    public const int DEFAULT_AUTO_AWAY_MINUTES = 10;

    public $incrementing = false;

    protected $primaryKey = 'workspace_id';

    protected $keyType = 'string';

    protected $table = 'team_settings';

    protected $guarded = ['workspace_id'];

    protected $attributes = [
        'hours_enabled' => false,
        'hours' => '{}',
        'closures' => '[]',
        'assignment_strategy' => 'off',
        'reassign_offline' => false,
        'reassign_manual' => false,
        'auto_away_minutes' => self::DEFAULT_AUTO_AWAY_MINUTES,
        'welcome_enabled' => false,
        'welcome_text' => '{}',
        'away_enabled' => false,
        'away_text' => '{}',
        'auto_message_cooldown_hours' => 12,
        'response_business_hours' => true,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'hours_enabled' => 'boolean',
            'hours' => 'array',
            'closures' => 'array',
            'reassign_offline' => 'boolean',
            'reassign_manual' => 'boolean',
            'default_capacity' => 'integer',
            'auto_away_minutes' => 'integer',
            'welcome_enabled' => 'boolean',
            'welcome_text' => 'array',
            'away_enabled' => 'boolean',
            'away_text' => 'array',
            'auto_message_cooldown_hours' => 'integer',
            'first_response_minutes' => 'integer',
            'next_response_minutes' => 'integer',
            'response_business_hours' => 'boolean',
        ];
    }

    /** The workspace's settings, or the defaults (not saved). */
    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    public function strategy(): AssignmentStrategy
    {
        return AssignmentStrategy::tryFrom($this->assignment_strategy) ?? AssignmentStrategy::Off;
    }

    public function weeklyHours(): WeeklyHours
    {
        return WeeklyHours::fromArray($this->hours);
    }

    public function closureDays(): Closures
    {
        return Closures::fromArray($this->closures);
    }

    /** Does anything here act on a customer's message? (Else the inbox's batches are not routed at all.) */
    private const string ROUTING_CACHE = 'team-routing';

    /**
     * Whether the workspace or one of its teams has a rule that acts on customer messages (the same rule as acts(),
     * plus a team's own assignment). On the webhook drain's path: cached per workspace (Generational, so a change
     * reaches the next batch), one statement when it isn't.
     */
    public static function anyRuleActs(string $workspaceId): bool
    {
        return Generational::remember(self::ROUTING_CACHE, $workspaceId, 600, static fn (): bool => self::loadAnyRuleActs());
    }

    /** After a change to the rules or the teams: now, and again once the shard's transaction commits. */
    public static function routingChanged(string $workspaceId): void
    {
        Generational::bump(self::ROUTING_CACHE, $workspaceId);
        DB::afterCommit(static fn () => rescue(static fn () => Generational::bump(self::ROUTING_CACHE, $workspaceId)));
    }

    private static function loadAnyRuleActs(): bool
    {
        // on the primary: the webhook drain's transaction is there, and a first read would open the read connection
        // (its tenant settings cost a statement of their own)
        return (bool) DB::selectOne(<<<'SQL'
            select exists (
                select 1 from team_settings
                where assignment_strategy <> 'off' or welcome_enabled or away_enabled
                   or first_response_minutes is not null or next_response_minutes is not null
            ) or exists (
                select 1 from team_teams where assignment_strategy in ('round_robin', 'least_busy')
            ) or exists (
                select 1 from team_branches where team_id is not null
            ) as acts
            SQL, [], false)?->acts;
    }

    public function acts(): bool
    {
        return $this->strategy() !== AssignmentStrategy::Off || $this->welcome_enabled || $this->away_enabled
            || $this->first_response_minutes !== null || $this->next_response_minutes !== null;
    }
}
