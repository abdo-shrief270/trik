<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Contacts\ContactMergeSteps;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\ConsentStatus;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Inbox\Application\ConversationMerge;
use stdClass;

/**
 * Merging two customers (#273) and their conversations (#236), in one transaction on the workspace's shard:
 *
 * 1. Both rows are locked, with those merged into the source earlier (in ContactConsents::LOCK_ORDER). The target keeps its
 *    phone and what the team typed; the source fills the blanks (name, email, language, custom fields), and its block and manual flag carry over when the target has none.
 * 2. Opt-outs carry over: a purpose the source revoked is revoked on the target too (a new ledger entry); grants don't
 *    (the opt-in was for the other number). The source's own ledger and timeline stay as they are (append-only).
 * 3. The conversations: a lone one moves, two fold into the target's (Inbox ConversationMerge), then every module moves
 *    its rows (App\Support\Contacts\ContactMergeStep: orders, deals and tasks, automation runs, clicks and touches, the
 *    assignment timeline…) and the folded conversation's row goes.
 * 4. The source stays as a hidden row (`merged_into_id`): its phone resolves to the target from now on (new messages,
 *    orders, stop words), and the conversation reads both numbers' messages. Rows merged into the source earlier now
 *    point at the target.
 * 5. `contacts_merges` keeps what moved: undo() puts it back within `contacts.merge.undo_hours` (24), as long as the
 *    target wasn't merged into someone else since (409 `merge-undo-blocked`, undo that one first). Consent entries
 *    written by the merge stay (the ledger is append-only, and an opt-out is never taken back silently).
 */
final class ContactMerges
{
    private const array FIELDS = ['name', 'email', 'language'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ContactActivity $activity,
        private readonly ContactConsents $consents,
        private readonly ConversationMerge $conversations,
        private readonly ContactMergeSteps $steps,
    ) {}

    /** @return array{id: string, target_id: string, source_id: string, undo_until: Carbon} */
    public function merge(string $targetId, string $sourceId, ?string $actorId): array
    {
        if ($targetId === $sourceId) {
            throw Problem::unprocessable('merge-same-contact', 'Pick two different customers to merge.');
        }
        if (! Str::isUuid($sourceId) || ! Contact::query()->whereKey($sourceId)->exists()) {
            throw Problem::invalid(['source_id' => ['Not a customer of this workspace.']]);
        }

        return DB::transaction(function () use ($targetId, $sourceId, $actorId): array {
            $rows = Contact::withMerged()->where(fn ($q) => $q->whereIn('id', [$targetId, $sourceId])->orWhere('merged_into_id', $sourceId))->orderByRaw(ContactConsents::LOCK_ORDER)->lockForUpdate()->get()->keyBy('id');
            $target = $rows[$targetId] ?? null;
            $source = $rows[$sourceId] ?? null;
            if ($target === null || $target->merged_into_id !== null) {
                throw Problem::notFound();
            }
            if ($source === null || $source->merged_into_id !== null) {
                throw Problem::conflict('contact-merged', 'That customer was already merged.');
            }

            $filled = $this->fill($target, $source);
            $revoked = [];
            $current = $this->consents->current($sourceId);
            $mine = $this->consents->current($targetId);
            foreach (ConsentPurpose::cases() as $purpose) {
                if ($current[$purpose->value]->status === ConsentStatus::Revoked && $mine[$purpose->value]->status !== ConsentStatus::Revoked
                    && $this->consents->revoke($targetId, $purpose, ConsentSource::Manual, $actorId)) {
                    $revoked[] = $purpose->value;
                }
            }

            $chained = array_values(array_map('strval', Contact::withMerged()->where('merged_into_id', $sourceId)->pluck('id')->all()));
            if ($chained !== []) {
                Contact::withMerged()->whereIn('id', $chained)->update(['merged_into_id' => $targetId]);
            }
            $source->forceFill(['merged_into_id' => $targetId, 'merged_at' => now()])->save();

            $folded = $this->conversations->fold($sourceId, $targetId);
            $conversation = $folded['mode'] === 'folded' ? ['from' => (string) $folded['from'], 'into' => (string) $folded['into']] : null;
            $moved = ['conversation' => $folded];
            foreach ($this->steps->all() as $key => $step) {
                $moved[$key] = $step->merge($sourceId, $targetId, $conversation);
            }
            $this->conversations->finish($folded);

            $id = (string) Str::uuid7();
            $until = now()->addHours(max(1, (int) config('contacts.merge.undo_hours', 24)));
            DB::table('contacts_merges')->insert([
                'id' => $id,
                'workspace_id' => $this->tenant->require(),
                'target_id' => $targetId,
                'source_id' => $sourceId,
                'filled' => json_encode(['fields' => $filled, 'revoked' => $revoked, 'chained' => $chained], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'moved' => json_encode($moved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'merged_by' => $actorId,
                'undo_until' => $until,
            ]);
            $this->activity->record($targetId, 'merged', $actorId, ['merge_id' => $id, 'source_id' => $sourceId]);
            $this->activity->record($sourceId, 'merged_into', $actorId, ['merge_id' => $id, 'target_id' => $targetId]);
            $this->activity->audit('contacts.contacts_merged', $actorId, ['merge_id' => $id, 'target_id' => $targetId, 'source_id' => $sourceId, 'fields' => array_keys($filled), 'revoked' => $revoked]);

            return ['id' => $id, 'target_id' => $targetId, 'source_id' => $sourceId, 'undo_until' => $until];
        }, 3);
    }

    /** Puts a merge back (within its window). */
    public function undo(string $mergeId, ?string $actorId): void
    {
        DB::transaction(function () use ($mergeId, $actorId): void {
            $merge = Str::isUuid($mergeId) ? DB::selectOne('select * from contacts_merges where workspace_id = ?::uuid and id = ?::uuid for update', [$this->tenant->require(), $mergeId]) : null;
            if ($merge === null) {
                throw Problem::notFound('merge-not-found', 'No such merge in this workspace.');
            }
            if ($merge->undone_at !== null) {
                throw Problem::conflict('merge-undone', 'This merge was already undone.');
            }
            if (Carbon::parse((string) $merge->undo_until)->isPast()) {
                throw Problem::conflict('merge-undo-expired', 'A merge can only be undone within '.(int) config('contacts.merge.undo_hours', 24).' hours.');
            }
            $targetId = (string) $merge->target_id;
            $sourceId = (string) $merge->source_id;
            $rows = Contact::withMerged()->where(fn ($q) => $q->whereIn('id', [$targetId, $sourceId])->orWhere('merged_into_id', $targetId))->orderByRaw(ContactConsents::LOCK_ORDER)->lockForUpdate()->get()->keyBy('id');
            $target = $rows[$targetId] ?? null;
            $source = $rows[$sourceId] ?? null;
            if ($target === null || $source === null || $target->merged_into_id !== null || $source->merged_into_id !== $targetId) {
                throw Problem::conflict('merge-undo-blocked', 'This customer was merged again since. Undo the later merge first.');
            }

            /** @var array{fields?: array<string, array{0: mixed, 1: mixed}>, chained?: list<string>} $filled */
            $filled = json_decode((string) $merge->filled, true) ?: [];
            /** @var array<string, mixed> $moved */
            $moved = json_decode((string) $merge->moved, true) ?: [];
            $folded = is_array($moved['conversation'] ?? null) ? $moved['conversation'] : ['mode' => 'none'];
            $conversation = ($folded['mode'] ?? null) === 'folded' ? ['from' => (string) $folded['from'], 'into' => (string) $folded['into']] : null;

            $source->forceFill(['merged_into_id' => null, 'merged_at' => null])->save();
            $this->keepOptOuts($targetId, $sourceId, $actorId);
            try {
                $this->conversations->restore($sourceId, $folded);
            } catch (UniqueConstraintViolationException $e) {
                // a message read the merged-away number's customer just before the merge committed and started a new
                // conversation for them after it (follow-up 2026-12-22): their conversation can't come back beside it.
                // Refused with a clear answer (the whole undo rolls back), never a 500.
                if (! str_contains($e->getMessage(), 'inbox_conversations')) {
                    throw $e;
                }
                throw Problem::conflict('merge-undo-new-conversation', 'A new chat with the merged customer\'s number started after the merge, so the merge can no longer be undone.');
            }
            foreach (array_reverse($this->steps->all(), true) as $key => $step) {
                $step->undo($sourceId, $targetId, $conversation, is_array($moved[$key] ?? null) ? $moved[$key] : []);
            }
            $chained = array_values(array_filter($filled['chained'] ?? [], fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));
            if ($chained !== []) {
                Contact::withMerged()->whereIn('id', $chained)->where('merged_into_id', $targetId)->update(['merged_into_id' => $sourceId]);
            }
            $this->unfill($target, $filled['fields'] ?? []);

            DB::update('update contacts_merges set undone_at = now(), undone_by = ? where id = ?::uuid', [$actorId, $mergeId]);
            $this->activity->record($targetId, 'merge_undone', $actorId, ['merge_id' => $mergeId, 'source_id' => $sourceId]);
            $this->activity->audit('contacts.merge_undone', $actorId, ['merge_id' => $mergeId, 'target_id' => $targetId, 'source_id' => $sourceId]);
        }, 3);
    }

    /**
     * While they were one customer, a stop word from either number belonged to the target, and wrote nothing when the target had opted out
     * already. So nobody can tell afterwards which number it came from, or that it came: what the target refuses now holds for both.
     * The team can grant it again by hand, for the one who agreed.
     */
    private function keepOptOuts(string $targetId, string $sourceId, ?string $actorId): void
    {
        foreach ($this->consents->current($targetId) as $purpose => $state) {
            if ($state->status === ConsentStatus::Revoked) {
                $this->consents->revoke($sourceId, ConsentPurpose::from($purpose), $state->source ?? ConsentSource::Manual, $state->source === ConsentSource::StopWord ? null : $actorId);
            }
        }
    }

    /**
     * The workspace's merges, newest first (cursor on created_at, id).
     *
     * @return list<array{id: string, target_id: string, source_id: string, merged_by: string|null, created_at: string, undo_until: string, undone_at: string|null, can_undo: bool}>
     */
    public function recent(?string $before, int $limit): array
    {
        $rows = DB::select(
            'select id, target_id, source_id, merged_by, created_at, undo_until, undone_at from contacts_merges where workspace_id = ?::uuid'
            .($before !== null ? ' and id < ?::uuid' : '').' order by id desc limit ?',
            [$this->tenant->require(), ...($before !== null ? [$before] : []), $limit],
        );
        $iso = fn (mixed $t): ?string => $t === null ? null : Carbon::parse((string) $t)->utc()->toIso8601String();

        return array_values(array_map(fn (stdClass $r): array => [
            'id' => (string) $r->id,
            'target_id' => (string) $r->target_id,
            'source_id' => (string) $r->source_id,
            'merged_by' => $r->merged_by === null ? null : (string) $r->merged_by,
            'created_at' => (string) $iso($r->created_at),
            'undo_until' => (string) $iso($r->undo_until),
            'undone_at' => $iso($r->undone_at),
            'can_undo' => $r->undone_at === null && Carbon::parse((string) $r->undo_until)->isFuture(),
        ], $rows));
    }

    /**
     * Fills the target's blanks from the source; returns what changed as field => [before, after].
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function fill(Contact $target, Contact $source): array
    {
        $changed = [];
        foreach (self::FIELDS as $field) {
            if (($target->{$field} === null || $target->{$field} === '') && $source->{$field} !== null && $source->{$field} !== '') {
                $changed[$field] = [$target->{$field}, $source->{$field}];
                $target->setAttribute($field, $source->{$field});
            }
        }
        $mine = $target->customAttributes();
        $theirs = array_diff_key($source->customAttributes(), $mine);
        if ($theirs !== []) {
            $changed['attributes'] = [$mine, [...$mine, ...$theirs]];
            $target->setAttribute('attributes', [...$mine, ...$theirs]);
        }
        if ($target->blocked_at === null && $source->blocked_at !== null) {
            $changed['blocked'] = [null, true];
            $target->forceFill(['blocked_at' => $source->blocked_at, 'blocked_by' => $source->blocked_by, 'blocked_reason' => $source->blocked_reason]);
        }
        if ($target->flagged_at === null && $source->flagged_at !== null) {
            $changed['flagged'] = [null, true];
            $target->forceFill(['flagged_at' => $source->flagged_at, 'flagged_by' => $source->flagged_by, 'flag_reason' => $source->flag_reason]);
        }
        if ($target->isDirty()) {
            $target->save();
        }

        return $changed;
    }

    /**
     * Takes back what fill() set, where the target still has it (an edit since then wins).
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $fields
     */
    private function unfill(Contact $target, array $fields): void
    {
        foreach (self::FIELDS as $field) {
            if (isset($fields[$field]) && $target->{$field} === $fields[$field][1]) {
                $target->setAttribute($field, $fields[$field][0]);
            }
        }
        if (isset($fields['attributes']) && is_array($fields['attributes'][1]) && $target->customAttributes() == $fields['attributes'][1]) {
            $target->setAttribute('attributes', is_array($fields['attributes'][0]) ? $fields['attributes'][0] : []);
        }
        if (isset($fields['blocked']) && $target->blocked_at !== null) {
            $target->forceFill(['blocked_at' => null, 'blocked_by' => null, 'blocked_reason' => null]);
        }
        if (isset($fields['flagged']) && $target->flagged_at !== null) {
            $target->forceFill(['flagged_at' => null, 'flagged_by' => null, 'flag_reason' => null]);
        }
        if ($target->isDirty()) {
            $target->save();
        }
    }
}
