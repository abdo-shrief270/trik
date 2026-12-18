<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;
use Modules\Team\Domain\Closures;
use Modules\Team\Domain\CustomerLanguage;
use Modules\Team\Domain\WeeklyHours;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\Workspaces\Application\AuditLog;

/**
 * The workspace's inbox rules as the API shows and changes them: working hours and closures (#59), the assignment
 * rule (#58), auto-away (#86), welcome and away messages (#132) and response-time targets (#231).
 */
final class InboxRules
{
    public const int MAX_MESSAGE_LENGTH = 1000;

    public function __construct(private readonly TenantContext $tenant, private readonly WorkingHours $hours, private readonly AuditLog $audit) {}

    /** @return array<string, mixed> */
    public function show(?TeamSettings $s = null): array
    {
        $s ??= TeamSettings::current();

        return [
            'timezone' => $this->hours->zone()->getName(),
            'open_now' => $this->hours->isOpen(now(), $s),
            'hours' => ['enabled' => $s->hours_enabled, 'days' => $s->weeklyHours()->toArray(), 'closures' => $s->closureDays()->toArray()],
            'assignment' => ['strategy' => $s->strategy()->value, 'reassign_offline' => $s->reassign_offline, 'reassign_manual' => $s->reassign_manual,
                'default_capacity' => $s->default_capacity],
            'auto_away_minutes' => $s->auto_away_minutes,
            'messages' => [
                'welcome' => ['enabled' => $s->welcome_enabled, 'text' => self::texts($s->welcome_text)],
                'away' => ['enabled' => $s->away_enabled, 'text' => self::texts($s->away_text)],
                'cooldown_hours' => $s->auto_message_cooldown_hours,
            ],
            'response_targets' => [
                'first_response_minutes' => $s->first_response_minutes,
                'next_response_minutes' => $s->next_response_minutes,
                'business_hours' => $s->response_business_hours,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated (InboxRulesRequest); only the fields sent change
     * @return array<string, mixed>
     */
    public function update(array $data, string $actorId): array
    {
        $s = TeamSettings::current();
        $before = $this->show($s);

        try {
            /** @var array<string, mixed> $hours */
            $hours = $data['hours'] ?? [];
            if (array_key_exists('days', $hours)) {
                $s->hours = WeeklyHours::fromArray((array) $hours['days'])->toArray();
            }
            if (array_key_exists('closures', $hours)) {
                $s->closures = Closures::fromArray((array) $hours['closures'])->toArray();
            }
        } catch (InvalidArgumentException $e) {
            throw Problem::invalid(['hours' => [$e->getMessage()]]);
        }
        $this->set($s, $hours, ['enabled' => 'hours_enabled']);
        $this->set($s, (array) ($data['assignment'] ?? []), ['strategy' => 'assignment_strategy', 'reassign_offline' => 'reassign_offline', 'reassign_manual' => 'reassign_manual', 'default_capacity' => 'default_capacity']);
        $this->set($s, $data, ['auto_away_minutes' => 'auto_away_minutes']);
        /** @var array<string, mixed> $messages */
        $messages = $data['messages'] ?? [];
        $this->set($s, $messages, ['cooldown_hours' => 'auto_message_cooldown_hours']);
        foreach (['welcome', 'away'] as $kind) {
            /** @var array<string, mixed> $m */
            $m = $messages[$kind] ?? [];
            $this->set($s, $m, ['enabled' => "{$kind}_enabled"]);
            if (array_key_exists('text', $m)) {
                $s->{"{$kind}_text"} = [...self::texts($s->{"{$kind}_text"}), ...array_map(fn (mixed $t): ?string => is_string($t) && trim($t) !== '' ? trim($t) : null, (array) $m['text'])];
            }
        }
        $this->set($s, (array) ($data['response_targets'] ?? []), ['first_response_minutes' => 'first_response_minutes', 'next_response_minutes' => 'next_response_minutes', 'business_hours' => 'response_business_hours']);

        if ($s->hours_enabled && $s->weeklyHours()->isEmpty()) {
            throw Problem::invalid(['hours.days' => ['Give at least one opening range to turn working hours on.']]);
        }
        foreach (['welcome', 'away'] as $kind) {
            if ($s->{"{$kind}_enabled"} && CustomerLanguage::pick($s->{"{$kind}_text"}, 'ar') === null) {
                throw Problem::invalid(["messages.{$kind}.text" => ['Write the message in Arabic or English (or both) to turn it on.']]);
            }
        }

        if (! $s->isDirty() && $s->exists) {
            return $before;
        }
        $s->workspace_id = $this->tenant->require();
        $room = $s->isDirty(['assignment_strategy', 'default_capacity', 'hours_enabled', 'hours', 'closures']);
        $s->save();
        TeamSettings::routingChanged($s->workspace_id);
        if ($room) {
            Assigner::sweepSoon($s->workspace_id); // a rule that assigns now, more room, or open now: the waiting conversations (#544)
        }
        $after = $this->show($s);
        $this->audit->workspace($this->tenant->require(), 'team.settings_changed', $actorId, data: ['changed' => array_keys(array_filter(
            $after,
            fn (mixed $v, string $k): bool => $k !== 'open_now' && $v != ($before[$k] ?? null),
            ARRAY_FILTER_USE_BOTH,
        ))]);

        return $after;
    }

    /**
     * @param  array<string, mixed>  $given
     * @param  array<string, string>  $map  request key => column
     */
    private function set(TeamSettings $s, array $given, array $map): void
    {
        foreach ($map as $key => $column) {
            if (array_key_exists($key, $given)) {
                $s->{$column} = $given[$key];
            }
        }
    }

    /**
     * @param  array<mixed>  $texts
     * @return array{ar: string|null, en: string|null}
     */
    private static function texts(array $texts): array
    {
        return ['ar' => is_string($texts['ar'] ?? null) ? $texts['ar'] : null, 'en' => is_string($texts['en'] ?? null) ? $texts['en'] : null];
    }
}
