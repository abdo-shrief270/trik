<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Inbox\Application\ConversationReader;
use Modules\Workspaces\Application\AuditLog;
use stdClass;

/**
 * Quality scorecards (#278). A checklist is a list of items (`key`, `label`, `weight` 1–10); a review answers each item
 * of a checklist (met or not, or left out as not applicable) for one agent, usually about one conversation. The score is
 * the weight met over the weight answered, 0–100. Scores over time: the average per agent per week or month.
 * A checklist with reviews is archived, never deleted, so old scores keep their meaning.
 */
final class Quality
{
    public const int MAX_ITEMS = 20;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly TeamPeople $people,
        private readonly ConversationReader $conversations,
        private readonly AuditLog $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function checklists(bool $withArchived = false): array
    {
        $rows = DB::table('team_quality_checklists')->where('workspace_id', $this->tenant->require())
            ->when(! $withArchived, fn ($q) => $q->whereNull('archived_at'))->orderBy('name')->get();

        return array_values(array_map(fn (stdClass $r): array => self::checklist($r), $rows->all()));
    }

    /**
     * @param  list<array{key: string, label: string, weight?: int}>  $items
     * @return array<string, mixed>
     */
    public function saveChecklist(?string $id, string $name, array $items, ?bool $archived, string $actorId): array
    {
        $ws = $this->tenant->require();
        $keys = array_column($items, 'key');
        if (count($keys) !== count(array_unique($keys))) {
            throw Problem::invalid(['items' => ['Each item needs its own key.']]);
        }
        $items = array_values(array_map(fn (array $i): array => ['key' => $i['key'], 'label' => trim($i['label']), 'weight' => (int) ($i['weight'] ?? 1)], $items));
        $now = now();
        if ($id === null) {
            $id = (string) Str::uuid7();
            DB::table('team_quality_checklists')->insert(['id' => $id, 'workspace_id' => $ws, 'name' => trim($name), 'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now]);
            $this->audit->workspace($ws, 'team.quality_checklist_created', $actorId, null, ['checklist_id' => $id]);
        } else {
            $this->find($id);
            $changes = ['name' => trim($name), 'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'updated_at' => $now];
            if ($archived !== null) {
                $changes['archived_at'] = $archived ? $now : null;
            }
            DB::table('team_quality_checklists')->where('id', $id)->update($changes);
            $this->audit->workspace($ws, 'team.quality_checklist_updated', $actorId, null, ['checklist_id' => $id]);
        }

        return self::checklist($this->find($id));
    }

    /**
     * @param  array<string, bool|null>  $answers  item key => met (null: not applicable)
     * @return array<string, mixed>
     */
    public function review(string $checklistId, string $agentId, ?string $conversationId, array $answers, ?string $comment, string $reviewerId): array
    {
        $checklist = $this->find($checklistId);
        if ($checklist->archived_at !== null) {
            throw Problem::invalid(['checklist_id' => ['This checklist is archived.']]);
        }
        $this->people->assertAgent($agentId, 'agent_id');
        if ($agentId === $reviewerId) {
            throw Problem::unprocessable('self-review', 'Reviews are of someone else\'s conversations.');
        }
        if ($conversationId !== null && $this->conversations->contactOf($conversationId) === null) {
            throw Problem::invalid(['conversation_id' => ['Not a conversation of this workspace.']]);
        }
        /** @var list<array{key: string, label: string, weight: int}> $items */
        $items = json_decode((string) $checklist->items, true);
        $known = array_column($items, 'weight', 'key');
        if (array_diff_key($answers, $known) !== []) {
            throw Problem::invalid(['answers' => ['Answer the checklist\'s items only.']]);
        }
        $answered = array_filter($answers, fn (?bool $met): bool => $met !== null);
        if ($answered === []) {
            throw Problem::invalid(['answers' => ['Answer at least one item.']]);
        }
        $total = array_sum(array_intersect_key($known, $answered));
        $met = array_sum(array_intersect_key($known, array_filter($answered)));
        $score = (int) round(100 * $met / max(1, $total));
        $ws = $this->tenant->require();
        $row = ['id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'checklist_id' => $checklistId, 'agent_id' => $agentId, 'conversation_id' => $conversationId,
            'reviewer_id' => $reviewerId, 'answers' => json_encode((object) $answers, JSON_THROW_ON_ERROR), 'score' => $score, 'comment' => $comment === null ? null : trim($comment), 'created_at' => now()];
        DB::table('team_quality_reviews')->insert($row);
        $this->audit->workspace($ws, 'team.quality_review_created', $reviewerId, $agentId, ['review_id' => $row['id'], 'score' => $score]);

        return self::review_((object) $row);
    }

    /** @return list<array<string, mixed>> newest first */
    public function reviews(?string $agentId, ?string $before, int $limit): array
    {
        $rows = DB::table('team_quality_reviews')->where('workspace_id', $this->tenant->require())
            ->when($agentId !== null, fn ($q) => $q->where('agent_id', $agentId))
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit($limit)->get();

        return array_values(array_map(fn (stdClass $r): array => self::review_($r), $rows->all()));
    }

    /**
     * The average score per agent per week or month (in the workspace's time zone) between two instants.
     *
     * @return list<array{agent_id: string, period: string, reviews: int, average: float}>
     */
    public function scores(CarbonImmutable $from, CarbonImmutable $to, string $interval, string $timezone, ?string $agentId): array
    {
        $unit = $interval === 'month' ? 'month' : 'week';
        $rows = DB::select(
            "select agent_id, to_char(date_trunc('{$unit}', created_at at time zone ?), 'YYYY-MM-DD') as period, count(*) as n, round(avg(score)::numeric, 1) as average"
            .' from team_quality_reviews where workspace_id = ?::uuid and created_at >= ?::timestamptz and created_at < ?::timestamptz'
            .($agentId !== null ? ' and agent_id = ?::uuid' : '')
            .' group by 1, 2 order by 2, 1',
            [$timezone, $this->tenant->require(), $from->format(DATE_ATOM), $to->format(DATE_ATOM), ...($agentId !== null ? [$agentId] : [])],
        );

        return array_values(array_map(fn (stdClass $r): array => ['agent_id' => (string) $r->agent_id, 'period' => (string) $r->period, 'reviews' => (int) $r->n, 'average' => (float) $r->average], $rows));
    }

    private function find(string $id): stdClass
    {
        $row = Str::isUuid($id) ? DB::table('team_quality_checklists')->where('workspace_id', $this->tenant->require())->where('id', $id)->first() : null;

        return $row ?? throw Problem::notFound('checklist-not-found', 'No such checklist in this workspace.');
    }

    /** @return array<string, mixed> */
    private static function checklist(stdClass $r): array
    {
        return [
            'id' => (string) $r->id,
            'name' => (string) $r->name,
            'items' => json_decode((string) $r->items, true),
            'archived' => $r->archived_at !== null,
            'created_at' => $r->created_at === null ? null : Carbon::parse($r->created_at)->utc()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function review_(stdClass $r): array
    {
        return [
            'id' => (string) $r->id,
            'checklist_id' => (string) $r->checklist_id,
            'agent_id' => (string) $r->agent_id,
            'conversation_id' => $r->conversation_id === null ? null : (string) $r->conversation_id,
            'reviewer_id' => (string) $r->reviewer_id,
            'answers' => json_decode((string) $r->answers, true) ?: (object) [],
            'score' => (int) $r->score,
            'comment' => $r->comment === null ? null : (string) $r->comment,
            'created_at' => Carbon::parse($r->created_at)->utc()->toIso8601String(),
        ];
    }
}
