<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Privacy\PersonalDataMask;
use Illuminate\Support\Carbon;
use Modules\Contacts\Infrastructure\Models\Deal;
use Modules\Contacts\Infrastructure\Models\LostReason;
use Modules\Contacts\Infrastructure\Models\PipelineStage;
use Modules\Contacts\Infrastructure\Models\Segment;
use Modules\Contacts\Infrastructure\Models\Task;

/**
 * API shapes of the CRM (WP27): segments, stages, lost reasons, deals, tasks and the customers they name. A customer is
 * `{id, name, phone}`, the phone masked without contacts.pii.view (#85). Lists load their customers in one query.
 */
final class CrmPresenter
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    /** @return array<string, mixed> */
    public static function segment(Segment $s, ?int $liveCount = null): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'description' => $s->description,
            'definition' => $s->definition,
            'count' => $liveCount ?? $s->last_count,
            'counted_at' => self::at($liveCount !== null ? now() : $s->counted_at),
            'created_by' => $s->created_by,
            'created_at' => self::at($s->created_at),
            'updated_at' => self::at($s->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function stage(PipelineStage $s, int $count = 0, int $value = 0): array
    {
        return ['id' => $s->id, 'key' => $s->key, 'name' => $s->name, 'kind' => $s->kind, 'position' => $s->position, 'deals' => $count, 'value' => $value];
    }

    /** @return array<string, mixed> */
    public static function reason(LostReason $r): array
    {
        return ['id' => $r->id, 'label' => $r->label, 'position' => $r->position, 'archived' => $r->archived_at !== null];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string|null, phone: string|null}>
     */
    public function customers(array $ids): array
    {
        $reveal = PersonalDataMask::reveals();
        $out = [];
        foreach ($this->contacts->find(array_values(array_unique(array_filter($ids)))) as $id => $c) {
            $out[$id] = ['id' => $c['id'], 'name' => $c['name'], 'phone' => PersonalDataMask::phone($c['phone'], $reveal)];
        }

        return $out;
    }

    /**
     * @param  array<string, array{id: string, name: string|null, phone: string|null}>  $customers
     * @return array<string, mixed>
     */
    public static function deal(Deal $d, array $customers): array
    {
        return [
            'id' => $d->id,
            'title' => $d->title,
            'value' => $d->value,
            'currency' => $d->currency,
            'status' => $d->status,
            'stage_id' => $d->stage_id,
            'contact' => $customers[$d->contact_id] ?? ['id' => $d->contact_id, 'name' => null, 'phone' => null],
            'owner_id' => $d->owner_id,
            'conversation_id' => $d->conversation_id,
            'order_id' => $d->order_id,
            'lost_reason_id' => $d->lost_reason_id,
            'lost_note' => $d->lost_note,
            'expected_close_on' => $d->expected_close_on?->toDateString(),
            'stage_entered_at' => self::at($d->stage_entered_at),
            'closed_at' => self::at($d->closed_at),
            'created_by' => $d->created_by,
            'created_at' => self::at($d->created_at),
            'updated_at' => self::at($d->updated_at),
        ];
    }

    /**
     * @param  array<string, array{id: string, name: string|null, phone: string|null}>  $customers
     * @return array<string, mixed>
     */
    public static function task(Task $t, array $customers): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'notes' => $t->notes,
            'status' => $t->status,
            'due_at' => self::at($t->due_at),
            'overdue' => $t->status === 'open' && $t->due_at->isPast(),
            'remind_at' => self::at($t->remind_at),
            'reminded_at' => self::at($t->reminded_at),
            'owner_id' => $t->owner_id,
            'contact' => $t->contact_id === null ? null : ($customers[$t->contact_id] ?? ['id' => $t->contact_id, 'name' => null, 'phone' => null]),
            'conversation_id' => $t->conversation_id,
            'deal_id' => $t->deal_id,
            'completed_at' => self::at($t->completed_at),
            'completed_by' => $t->completed_by,
            'created_by' => $t->created_by,
            'created_at' => self::at($t->created_at),
            'updated_at' => self::at($t->updated_at),
        ];
    }

    public static function at(mixed $t): ?string
    {
        return $t === null ? null : Carbon::parse($t)->utc()->toIso8601String();
    }
}
