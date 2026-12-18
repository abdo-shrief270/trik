<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Cache\Generational;
use App\Support\Http\Problem;
use App\Support\Inbox\TeamDirectory;
use Illuminate\Support\Facades\DB;
use Modules\Ai\Domain\AgentAction;
use Modules\Ai\Infrastructure\Models\AiSettings;
use Modules\Workspaces\Application\AuditLog;

/** The agent's configuration (#263, #261, #259) and the AI budget, audited in the workspace log. */
final class AgentSettings
{
    /** Generational cache of "is the agent on" per workspace: the inbound path reads it once per webhook batch. */
    public const string ENABLED_CACHE = 'ai.agent_enabled';

    public static function agentEnabled(string $workspaceId): bool
    {
        return Generational::remember(self::ENABLED_CACHE, $workspaceId, 3600, static fn (): bool => (bool) AiSettings::query()->value('agent_enabled'));
    }

    public function __construct(private readonly AuditLog $audit, private readonly TeamDirectory $teams) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $text = ['nullable', 'string', 'max:1000'];

        return [
            'agent_enabled' => ['sometimes', 'boolean'],
            'brand_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'tone' => ['sometimes', 'in:friendly,formal,playful,concise'],
            'greeting' => ['sometimes', 'array:ar,en'], 'greeting.ar' => $text, 'greeting.en' => $text,
            'handoff_message' => ['sometimes', 'array:ar,en'], 'handoff_message.ar' => $text, 'handoff_message.en' => $text,
            'reply_language' => ['sometimes', 'in:match,ar,en'],
            'dialect' => ['sometimes', 'in:match,egyptian,gulf,levantine,msa'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'escalation_topics' => ['sometimes', 'array', 'max:50'], 'escalation_topics.*' => ['string', 'min:2', 'max:80', 'distinct'],
            'allowed_actions' => ['sometimes', 'array'], 'allowed_actions.*' => ['string', 'in:'.implode(',', AgentAction::values()), 'distinct'],
            'use_catalog' => ['sometimes', 'boolean'],
            'handoff_team_id' => ['sometimes', 'nullable', 'uuid'],
            'max_turns' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'monthly_budget_micros' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
        ];
    }

    /** @param array<string, mixed> $data validated with rules() */
    public function update(array $data, string $actorId, string $workspaceId): AiSettings
    {
        if (isset($data['handoff_team_id']) && is_string($data['handoff_team_id']) && ! $this->teams->exists($data['handoff_team_id'])) {
            throw Problem::invalid(['handoff_team_id' => ['No such team in this workspace.']]);
        }
        if (isset($data['escalation_topics']) && is_array($data['escalation_topics'])) {
            $data['escalation_topics'] = array_values(array_map(fn (mixed $t): string => trim((string) $t), $data['escalation_topics']));
        }
        if (isset($data['allowed_actions']) && is_array($data['allowed_actions'])) {
            $data['allowed_actions'] = array_values($data['allowed_actions']);
        }

        return DB::transaction(function () use ($data, $actorId, $workspaceId): AiSettings {
            $settings = AiSettings::query()->lockForUpdate()->first() ?? new AiSettings;
            $before = self::present($settings);
            $settings->fill([...$data, 'updated_by' => $actorId, 'updated_at' => now()])->save();
            Generational::invalidate(self::ENABLED_CACHE, $workspaceId);
            $after = self::present($settings);
            $changed = array_keys(array_filter($after, fn (mixed $v, string $k): bool => $v != ($before[$k] ?? null), ARRAY_FILTER_USE_BOTH));
            if ($changed !== []) {
                $this->audit->workspace($workspaceId, 'ai.settings_updated', $actorId, null, [
                    'changed' => array_values(array_diff($changed, ['updated_at', 'updated_by'])),
                    'agent_enabled' => $settings->agent_enabled, 'allowed_actions' => $settings->allowed_actions, 'monthly_budget_micros' => $settings->monthly_budget_micros,
                ]);
            }

            return $settings;
        });
    }

    /** @return array<string, mixed> */
    public static function present(AiSettings $s): array
    {
        return [
            'agent_enabled' => $s->agent_enabled, 'brand_name' => $s->brand_name, 'tone' => $s->tone->value,
            'greeting' => ['ar' => $s->greeting['ar'] ?? null, 'en' => $s->greeting['en'] ?? null],
            'handoff_message' => ['ar' => $s->handoff_message['ar'] ?? null, 'en' => $s->handoff_message['en'] ?? null],
            'reply_language' => $s->reply_language, 'dialect' => $s->dialect, 'instructions' => $s->instructions,
            'escalation_topics' => $s->escalation_topics, 'allowed_actions' => $s->allowed_actions, 'use_catalog' => $s->use_catalog,
            'handoff_team_id' => $s->handoff_team_id, 'max_turns' => $s->max_turns, 'monthly_budget_micros' => $s->monthly_budget_micros,
            'updated_by' => $s->updated_by, 'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }
}
