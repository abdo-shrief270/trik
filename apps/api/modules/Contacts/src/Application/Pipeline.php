<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Contacts\Infrastructure\Models\Deal;
use Modules\Contacts\Infrastructure\Models\LostReason;
use Modules\Contacts\Infrastructure\Models\PipelineStage;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\OrderReader;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The sales pipeline (#270) and lost reasons (#271). Stages are the workspace's own (each `open`, `won` or `lost`);
 * a workspace starts with six (new lead → contacted → interested → customer → repeat customer, and lost), created the
 * first time the pipeline is read, which the clients translate by `key` while the name is unchanged. A deal belongs to
 * a customer and may point at their conversation and an order; moving it into a won or lost stage closes it, a lost
 * one with a reason when the workspace keeps reasons (422 `lost-reason-required`). Every change is on the customer's
 * timeline (`deal_*`) and in the audit log.
 */
final class Pipeline
{
    /** key => [name, kind] */
    public const array DEFAULT_STAGES = [
        'new_lead' => ['New lead', 'open'],
        'contacted' => ['Contacted', 'open'],
        'interested' => ['Interested', 'open'],
        'customer' => ['Customer', 'won'],
        'repeat_customer' => ['Repeat customer', 'won'],
        'lost' => ['Lost', 'lost'],
    ];

    public const array DEFAULT_REASONS = ['Price too high', 'No reply', 'Bought elsewhere', 'Delivery time', 'Not interested'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ContactActivity $activity,
        private readonly ConversationReader $conversations,
        private readonly OrderReader $orders,
        private readonly TeamMembers $members,
        private readonly WorkspaceLocale $locale,
    ) {}

    /**
     * The stages in order, created with the defaults the first time (under a per-workspace lock).
     *
     * @return list<PipelineStage>
     */
    public function stages(): array
    {
        $stages = PipelineStage::query()->orderBy('position')->orderBy('id')->get()->all();
        if ($stages !== []) {
            return array_values($stages);
        }

        return DB::transaction(function (): array {
            $this->lock();
            if (! PipelineStage::query()->exists()) {
                $i = 0;
                foreach (self::DEFAULT_STAGES as $key => [$name, $kind]) {
                    PipelineStage::query()->create(['key' => $key, 'name' => $name, 'kind' => $kind, 'position' => $i++]);
                }
                foreach (self::DEFAULT_REASONS as $j => $label) {
                    LostReason::query()->create(['label' => $label, 'position' => $j]);
                }
            }

            return array_values(PipelineStage::query()->orderBy('position')->orderBy('id')->get()->all());
        });
    }

    /**
     * Replaces the stages with this list, in order: an `id` keeps a stage (renamed or moved), no id adds one. A stage
     * left out is deleted, only if no deal is in it (409 `stage-has-deals`). At least one open stage.
     *
     * @param  list<array{id?: string|null, name: string, kind: string}>  $list
     * @return list<PipelineStage>
     */
    public function replaceStages(array $list, ?string $actorId): array
    {
        $this->stages();
        if (! in_array('open', array_column($list, 'kind'), true)) {
            throw Problem::invalid(['stages' => ['Keep at least one open stage.']]);
        }
        $names = array_map(fn (array $s): string => mb_strtolower(trim($s['name'])), $list);
        if (count($names) !== count(array_unique($names))) {
            throw Problem::invalid(['stages' => ['Two stages have the same name.']]);
        }

        return DB::transaction(function () use ($list, $actorId): array {
            $this->lock();
            $current = PipelineStage::query()->get()->keyBy('id');
            $keep = [];
            foreach ($list as $i => $item) {
                $id = $item['id'] ?? null;
                if ($id !== null && ! $current->has($id)) {
                    throw Problem::invalid(["stages.{$i}.id" => ['Not one of this workspace\'s stages.']]);
                }
                $stage = $id !== null ? $current[$id] : new PipelineStage;
                $kindChanged = $stage->exists && $stage->kind !== $item['kind'];
                $stage->fill(['name' => trim($item['name']), 'kind' => $item['kind'], 'position' => $i]);
                if ($stage->exists && $stage->isDirty('name') && $stage->key !== null) {
                    $stage->key = null; // renamed: the seller's own name from now on
                }
                $stage->save();
                if ($kindChanged && Deal::query()->where('stage_id', $stage->id)->exists()) {
                    throw Problem::conflict('stage-has-deals', 'Move the deals out of a stage before changing whether it is open, won or lost.');
                }
                $keep[] = $stage->id;
            }
            $removed = $current->keys()->diff($keep)->values()->all();
            if ($removed !== []) {
                if (Deal::query()->whereIn('stage_id', $removed)->exists()) {
                    throw Problem::conflict('stage-has-deals', 'Move the deals out of a stage before removing it.');
                }
                PipelineStage::query()->whereIn('id', $removed)->delete();
            }
            $this->activity->audit('contacts.pipeline_stages_updated', $actorId, ['stages' => count($keep)]);

            return array_values(PipelineStage::query()->orderBy('position')->orderBy('id')->get()->all());
        });
    }

    /** @return list<LostReason> the reasons in use, in order */
    public function reasons(bool $withArchived = false): array
    {
        $this->stages();

        return array_values(LostReason::query()->when(! $withArchived, fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('position')->orderBy('id')->get()->all());
    }

    /**
     * Replaces the reasons in use: an `id` keeps one (relabelled), no id adds one, one left out is archived (the deals
     * that name it, and the report, keep it).
     *
     * @param  list<array{id?: string|null, label: string}>  $list
     * @return list<LostReason>
     */
    public function replaceReasons(array $list, ?string $actorId): array
    {
        $this->stages();

        return DB::transaction(function () use ($list, $actorId): array {
            $this->lock();
            $current = LostReason::query()->get()->keyBy('id');
            $keep = [];
            foreach ($list as $i => $item) {
                $id = $item['id'] ?? null;
                if ($id !== null && ! $current->has($id)) {
                    throw Problem::invalid(["reasons.{$i}.id" => ['Not one of this workspace\'s lost reasons.']]);
                }
                $reason = $id !== null ? $current[$id] : new LostReason;
                $reason->fill(['label' => trim($item['label']), 'position' => $i, 'archived_at' => null])->save();
                $keep[] = $reason->id;
            }
            LostReason::query()->whereNotIn('id', $keep)->whereNull('archived_at')->update(['archived_at' => now()]);
            $this->activity->audit('contacts.lost_reasons_updated', $actorId, ['reasons' => count($keep)]);

            return $this->reasons();
        });
    }

    /**
     * @param  array{contact_id: string, title: string, value?: int, stage_id?: string|null, owner_id?: string|null, conversation_id?: string|null, order_id?: string|null, expected_close_on?: string|null}  $data
     */
    public function create(array $data, ?string $actorId): Deal
    {
        $stages = $this->stages();
        Contact::query()->find($data['contact_id']) ?? throw Problem::invalid(['contact_id' => ['Not a customer of this workspace.']]);
        $stage = isset($data['stage_id']) ? $this->stage($data['stage_id']) : $stages[0];
        if ($stage->kind !== 'open') {
            throw Problem::invalid(['stage_id' => ['A new deal starts in an open stage.']]);
        }
        $this->checkLinks($data['contact_id'], $data);
        if (isset($data['owner_id'])) {
            $this->members->assertOwner((string) $data['owner_id']);
        }

        $currency = $this->locale->get($this->tenant->require())['currency'];

        return DB::transaction(function () use ($data, $stage, $currency, $actorId): Deal {
            $deal = Deal::query()->create([
                'contact_id' => $data['contact_id'],
                'stage_id' => $stage->id,
                'title' => trim($data['title']),
                'value' => (int) ($data['value'] ?? 0),
                // typed in the workspace's own minor units (1.250 KWD is 1250)
                'currency' => $currency,
                'owner_id' => $data['owner_id'] ?? $actorId,
                'conversation_id' => $data['conversation_id'] ?? null,
                'order_id' => $data['order_id'] ?? null,
                'expected_close_on' => $data['expected_close_on'] ?? null,
                'status' => 'open',
                'stage_entered_at' => now(),
                'created_by' => $actorId,
            ]);
            $this->activity->record($deal->contact_id, 'deal_created', $actorId, ['deal_id' => $deal->id, 'stage_id' => $stage->id]);
            $this->activity->audit('contacts.deal_created', $actorId, ['deal_id' => $deal->id, 'contact_id' => $deal->contact_id]);

            return $deal;
        });
    }

    /**
     * Title, value, owner, links and the expected close date; the stage moves with move().
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Deal $deal, array $data, ?string $actorId): Deal
    {
        $this->checkLinks($deal->contact_id, $data);
        if (isset($data['owner_id']) && $data['owner_id'] !== $deal->owner_id) {
            $this->members->assertOwner((string) $data['owner_id']);
        }

        return DB::transaction(function () use ($deal, $data, $actorId): Deal {
            $deal = Deal::query()->lockForUpdate()->findOrFail($deal->id);
            foreach (['title', 'value', 'owner_id', 'conversation_id', 'order_id', 'expected_close_on'] as $field) {
                if (array_key_exists($field, $data)) {
                    $deal->setAttribute($field, is_string($data[$field]) ? trim($data[$field]) : $data[$field]);
                }
            }
            $changed = array_keys($deal->getDirty());
            if ($changed === []) {
                return $deal;
            }
            $deal->save();
            $this->activity->audit('contacts.deal_updated', $actorId, ['deal_id' => $deal->id, 'fields' => $changed]);

            return $deal;
        });
    }

    /**
     * Moves a deal to a stage: won or lost closes it (lost with a reason when the workspace has any), open reopens it.
     */
    public function move(Deal $deal, string $stageId, ?string $reasonId, ?string $note, ?string $actorId): Deal
    {
        $stage = $this->stage($stageId);
        $reason = null;
        if ($stage->kind === 'lost') {
            if ($reasonId !== null) {
                $reason = LostReason::query()->whereNull('archived_at')->find($reasonId) ?? throw Problem::invalid(['lost_reason_id' => ['Not one of this workspace\'s lost reasons.']]);
            } elseif (LostReason::query()->whereNull('archived_at')->exists()) {
                throw Problem::unprocessable('lost-reason-required', 'Pick why this deal was lost.');
            }
        } elseif ($reasonId !== null) {
            throw Problem::invalid(['lost_reason_id' => ['Only a lost deal has a lost reason.']]);
        }

        return DB::transaction(function () use ($deal, $stage, $reason, $note, $actorId): Deal {
            $deal = Deal::query()->lockForUpdate()->findOrFail($deal->id);
            if ($deal->stage_id === $stage->id && $deal->lost_reason_id === $reason?->id) {
                return $deal;
            }
            $from = $deal->stage_id;
            $deal->forceFill([
                'stage_id' => $stage->id,
                'status' => $stage->kind,
                'stage_entered_at' => $deal->stage_id === $stage->id ? $deal->stage_entered_at : now(),
                'closed_at' => $stage->kind === 'open' ? null : ($deal->status === $stage->kind ? $deal->closed_at : now()),
                'lost_reason_id' => $reason?->id,
                'lost_note' => $stage->kind === 'lost' && $note !== null && trim($note) !== '' ? trim($note) : null,
            ])->save();
            $type = match ($stage->kind) {
                'won' => 'deal_won',
                'lost' => 'deal_lost',
                default => 'deal_moved',
            };
            $this->activity->record($deal->contact_id, $type, $actorId, array_filter(['deal_id' => $deal->id, 'from' => $from, 'to' => $stage->id, 'lost_reason_id' => $reason?->id]));
            $this->activity->audit('contacts.deal_moved', $actorId, ['deal_id' => $deal->id, 'from' => $from, 'to' => $stage->id]);

            return $deal;
        });
    }

    public function delete(Deal $deal, ?string $actorId): void
    {
        DB::transaction(function () use ($deal, $actorId): void {
            $deal->delete();
            $this->activity->audit('contacts.deal_deleted', $actorId, ['deal_id' => $deal->id, 'contact_id' => $deal->contact_id]);
        });
    }

    /**
     * Each stage with its open deals' count and value (the board's columns). One query.
     *
     * @return array<string, array{count: int, value: int}>
     */
    public function totals(): array
    {
        $out = [];
        foreach (DB::select('select stage_id, count(*) as n, coalesce(sum(value), 0) as v from contacts_deals where workspace_id = ?::uuid group by stage_id', [$this->tenant->require()]) as $row) {
            $out[(string) $row->stage_id] = ['count' => (int) $row->n, 'value' => (int) $row->v];
        }

        return $out;
    }

    /**
     * Deals closed between two instants: won and lost (count and value), lost by reason, and the win rate. Two queries.
     *
     * @return array<string, mixed>
     */
    public function report(Carbon $from, Carbon $to): array
    {
        $ws = $this->tenant->require();
        $totals = DB::selectOne(
            "select count(*) filter (where status = 'won') as won, coalesce(sum(value) filter (where status = 'won'), 0) as won_value,"
            ." count(*) filter (where status = 'lost') as lost, coalesce(sum(value) filter (where status = 'lost'), 0) as lost_value"
            .' from contacts_deals where workspace_id = ?::uuid and closed_at >= ? and closed_at < ?',
            [$ws, $from, $to],
        );
        $won = (int) ($totals->won ?? 0);
        $lost = (int) ($totals->lost ?? 0);
        $byReason = [];
        foreach (DB::select(
            'select d.lost_reason_id, r.label, r.archived_at is not null as archived, count(*) as n, coalesce(sum(d.value), 0) as v from contacts_deals d'
            .' left join contacts_lost_reasons r on r.id = d.lost_reason_id'
            ." where d.workspace_id = ?::uuid and d.status = 'lost' and d.closed_at >= ? and d.closed_at < ? group by 1, 2, 3 order by n desc, r.label",
            [$ws, $from, $to],
        ) as $row) {
            $byReason[] = [
                'reason_id' => $row->lost_reason_id === null ? null : (string) $row->lost_reason_id,
                'label' => $row->label === null ? null : (string) $row->label,
                'archived' => (bool) $row->archived,
                'count' => (int) $row->n,
                'value' => (int) $row->v,
                'share' => $lost > 0 ? round((int) $row->n / $lost, 3) : null,
            ];
        }

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'won' => ['count' => $won, 'value' => (int) ($totals->won_value ?? 0)],
            'lost' => ['count' => $lost, 'value' => (int) ($totals->lost_value ?? 0)],
            'win_rate' => $won + $lost > 0 ? round($won / ($won + $lost), 3) : null,
            'lost_by_reason' => $byReason,
        ];
    }

    public function stage(string $id): PipelineStage
    {
        return (Str::isUuid($id) ? PipelineStage::query()->find($id) : null) ?? throw Problem::invalid(['stage_id' => ['Not one of this workspace\'s stages.']]);
    }

    /**
     * The conversation and order a deal points at must be the same customer's (another workspace's are not found).
     *
     * @param  array<string, mixed>  $data
     */
    private function checkLinks(string $contactId, array $data): void
    {
        if (isset($data['conversation_id']) && (Str::isUuid((string) $data['conversation_id']) ? $this->conversations->contactOf((string) $data['conversation_id']) : null) !== $contactId) {
            throw Problem::invalid(['conversation_id' => ['Not this customer\'s conversation.']]);
        }
        if (isset($data['order_id']) && (Str::isUuid((string) $data['order_id']) ? $this->orders->find((string) $data['order_id'])?->contactId : null) !== $contactId) {
            throw Problem::invalid(['order_id' => ['Not one of this customer\'s orders.']]);
        }
    }

    private function lock(): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['contacts-pipeline:'.$this->tenant->require()]);
    }
}
