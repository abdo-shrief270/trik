<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Domain\SegmentDefinition;
use Modules\Contacts\Infrastructure\Models\Segment;
use Modules\Inbox\Application\ConversationTags;
use stdClass;

/**
 * Dynamic segments (#75, #124): saved filters over the workspace's contacts, evaluated when read, so they update
 * themselves. The audiences of Campaigns (ContactConsents' audience with a segment) and a condition of Automations
 * (`contact.segment`).
 *
 * - `count()` is one statement over the workspace (SegmentCompiler's set form), bounded by `statement_timeout`
 *   (`contacts.segments.timeout_ms`): a definition too heavy for it answers 503 `segment-timeout`, never a stuck worker.
 * - `among()` checks a chunk of ids (up to 5,000) with the per-row form: a campaign streaming 1,000 recipients a chunk
 *   never aggregates the workspace's orders again.
 * - Merged contacts (#273) are never members; blocked ones are (audiences leave them out themselves).
 * - Deleting a segment hides it (`deleted_at`): campaigns and automations that name it keep their audience.
 */
final class Segments
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SegmentCompiler $compiler,
        private readonly ContactAttributes $attributes,
        private readonly ContactActivity $activity,
        private readonly ConversationTags $tags,
    ) {}

    /**
     * A definition as stored, or 422 with what is wrong (by path under `definition`): the shape, custom fields the
     * workspace has, tags it has.
     *
     * @return array{match: string, rules: list<array<string, mixed>>}
     */
    public function check(mixed $definition): array
    {
        $problems = SegmentDefinition::problems($definition);
        if ($problems !== []) {
            throw Problem::invalid(array_combine(array_map(fn (string $p): string => $p === 'definition' ? 'definition' : "definition.{$p}", array_keys($problems)), array_map(fn (string $m): array => [$m], $problems)));
        }
        /** @var array<string, mixed> $definition */
        $normalized = SegmentDefinition::normalize($definition);
        $unknown = array_diff(SegmentDefinition::attributeKeys($normalized), array_keys($this->attributes->byKey()));
        if ($unknown !== []) {
            throw Problem::invalid(['definition' => ['Unknown custom field: '.implode(', ', $unknown).'.']]);
        }
        $tagIds = [];
        foreach (SegmentDefinition::conditions($normalized) as $rule) {
            if ($rule['field'] === 'tag') {
                $tagIds[] = (string) $rule['value'];
            }
        }
        if ($tagIds !== []) {
            $this->tags->known(array_values(array_unique($tagIds))); // 422 unknown-tag for another workspace's tag
        }

        return $normalized;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?string $actorId): Segment
    {
        $definition = $this->check($data['definition'] ?? null);

        return DB::transaction(function () use ($data, $definition, $actorId): Segment {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['contacts-segments:'.$this->tenant->require()]);
            if (Segment::query()->whereNull('deleted_at')->count() >= (int) config('contacts.segments.max', 100)) {
                throw Problem::conflict('segment-limit', 'This workspace has the most segments it can keep. Delete one first.');
            }
            $this->nameFree((string) $data['name']);
            $segment = Segment::query()->create([
                'name' => trim((string) $data['name']),
                'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
                'definition' => $definition,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);
            $this->activity->audit('contacts.segment_created', $actorId, ['segment_id' => $segment->id]);

            return $segment;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Segment $segment, array $data, ?string $actorId): Segment
    {
        $definition = array_key_exists('definition', $data) ? $this->check($data['definition']) : null;

        return DB::transaction(function () use ($segment, $data, $definition, $actorId): Segment {
            if (isset($data['name']) && mb_strtolower(trim((string) $data['name'])) !== mb_strtolower($segment->name)) {
                $this->nameFree((string) $data['name'], $segment->id);
                $segment->name = trim((string) $data['name']);
            } elseif (isset($data['name'])) {
                $segment->name = trim((string) $data['name']);
            }
            if (array_key_exists('description', $data)) {
                $segment->description = is_string($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null;
            }
            if ($definition !== null && $definition != $segment->definition) {
                $segment->definition = $definition;
                $segment->last_count = null;
                $segment->counted_at = null;
            }
            if (! $segment->isDirty()) {
                return $segment;
            }
            $segment->updated_by = $actorId;
            $segment->save();
            $this->activity->audit('contacts.segment_updated', $actorId, ['segment_id' => $segment->id]);

            return $segment;
        });
    }

    public function delete(Segment $segment, ?string $actorId): void
    {
        DB::transaction(function () use ($segment, $actorId): void {
            $segment->forceFill(['deleted_at' => now(), 'updated_by' => $actorId])->save();
            $this->activity->audit('contacts.segment_deleted', $actorId, ['segment_id' => $segment->id]);
        });
    }

    /** A live segment of the active workspace, or 404. */
    public function find(string $id): Segment
    {
        return (Str::isUuid($id) ? Segment::query()->whereNull('deleted_at')->find($id) : null) ?? throw Problem::notFound('segment-not-found', 'No such segment in this workspace.');
    }

    /** Is this a segment of the active workspace (not deleted)? For Campaigns and Automations, when they save one. */
    public function exists(string $id): bool
    {
        return Str::isUuid($id) && Segment::query()->whereNull('deleted_at')->whereKey($id)->exists();
    }

    /**
     * The contacts matching a definition (the preview, a saved segment's live count). One statement.
     *
     * @param  array<string, mixed>  $definition  a checked definition
     */
    public function count(array $definition): int
    {
        [$where, $bindings] = $this->compiler->compile($definition);

        return $this->bounded(fn (): int => (int) (DB::selectOne(
            "select count(*) as n from contacts_contacts c where c.workspace_id = ?::uuid and c.merged_into_id is null and {$where}",
            [$this->tenant->require(), ...$bindings],
        )->n ?? 0));
    }

    /** A saved segment's live count, stored on it (the list shows the last one). */
    public function refreshCount(Segment $segment): int
    {
        $count = $this->count($segment->definition);
        Segment::query()->whereKey($segment->id)->update(['last_count' => $count, 'counted_at' => now()]);
        $segment->forceFill(['last_count' => $count, 'counted_at' => now()]);

        return $count;
    }

    /**
     * One page of a definition's contacts in id order (the members list, the preview's sample): ids after `$after`.
     *
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    public function page(array $definition, ?string $after, int $limit): array
    {
        [$where, $bindings] = $this->compiler->compile($definition);
        $limit = max(1, min(200, $limit));

        return $this->bounded(fn (): array => array_values(array_map(fn (stdClass $r): string => (string) $r->id, DB::select(
            "select c.id from contacts_contacts c where c.workspace_id = ?::uuid and c.merged_into_id is null and c.id > ?::uuid and {$where} order by c.id limit ?",
            [$this->tenant->require(), $after ?? '00000000-0000-0000-0000-000000000000', ...$bindings, $limit],
        ))));
    }

    /**
     * Which of these contacts are in the segment (deleted segments included: an audience that names one keeps it).
     * The per-row form, one statement per 5,000 ids. An unknown segment has no members.
     *
     * @param  list<string>  $contactIds
     * @return list<string>
     */
    public function among(string $segmentId, array $contactIds): array
    {
        $segment = Str::isUuid($segmentId) ? Segment::query()->find($segmentId) : null;
        $contactIds = array_values(array_unique(array_filter($contactIds, fn (string $id): bool => Str::isUuid($id))));
        if ($segment === null || $contactIds === []) {
            return [];
        }
        [$where, $bindings] = $this->compiler->compile($segment->definition, perRow: true);
        $out = [];
        foreach (array_chunk($contactIds, 5000) as $chunk) {
            foreach (DB::select(
                "select c.id from contacts_contacts c where c.workspace_id = ?::uuid and c.id = any(?::uuid[]) and c.merged_into_id is null and {$where}",
                [$this->tenant->require(), '{'.implode(',', $chunk).'}', ...$bindings],
            ) as $row) {
                $out[] = (string) $row->id;
            }
        }

        return $out;
    }

    /** Is this contact in the segment? (Automations' `contact.segment`.) */
    public function contains(string $segmentId, string $contactId): bool
    {
        return $this->among($segmentId, [$contactId]) !== [];
    }

    /**
     * A saved segment's definition, deleted ones included (an audience that names it), compiled as a set condition on
     * `contacts_contacts c` for ContactConsents' audience counts.
     *
     * @return array{0: string, 1: list<mixed>}|null
     */
    public function condition(string $segmentId): ?array
    {
        $segment = Str::isUuid($segmentId) ? Segment::query()->find($segmentId) : null;

        return $segment === null ? null : $this->compiler->compile($segment->definition);
    }

    /**
     * Runs a segment query with a statement timeout and enough work_mem for its id sets to stay hashed (inside its own
     * transaction or savepoint): a heavy definition on a big workspace answers 503 `segment-timeout` instead of holding
     * a worker.
     *
     * @template T
     *
     * @param  callable(): T  $query
     * @return T
     */
    public function bounded(callable $query): mixed
    {
        try {
            return DB::transaction(function () use ($query): mixed {
                // inside a caller's transaction `set local` would outlive this savepoint: put the previous values back
                $previous = DB::selectOne("select current_setting('statement_timeout') as t, current_setting('work_mem') as m");
                DB::statement(sprintf("set local statement_timeout = '%dms'", max(100, (int) config('contacts.segments.timeout_ms', 15_000))));
                // the order-history sets stay hashed lookups at 1M contacts (config contacts.segments.work_mem_mb)
                DB::statement(sprintf("set local work_mem = '%dMB'", max(4, min(1024, (int) config('contacts.segments.work_mem_mb', 64)))));
                $result = $query();
                DB::statement('select set_config(\'statement_timeout\', ?, true), set_config(\'work_mem\', ?, true)', [(string) ($previous->t ?? '0'), (string) ($previous->m ?? '4MB')]);

                return $result;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '57014') {
                throw Problem::make(503, 'segment-timeout', 'This segment takes too long to count. Narrow it down (fewer order-history conditions) and try again.');
            }
            throw $e;
        }
    }

    private function nameFree(string $name, ?string $except = null): void
    {
        $taken = Segment::query()->whereNull('deleted_at')->whereRaw('lower(name) = lower(?)', [trim($name)])
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($taken) {
            throw Problem::conflict('segment-name-taken', 'Another segment already has this name.');
        }
    }
}
