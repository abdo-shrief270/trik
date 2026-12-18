<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Tenancy\TenantContext;

/**
 * The inbox side of dynamic segments (#75: Contacts' SegmentCompiler): tags on the customer's conversation and when the
 * customer last wrote (`last_inbound_at`), as SQL conditions on a contact id column. One conversation per customer, so
 * each is a set (`in`, computed once, for a workspace-wide count) or an `exists` lookup per row (a chunk of ids). Values
 * are bindings.
 */
final class ConversationSegmentConditions
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** @return array{0: string, 1: list<mixed>} */
    public function tag(bool $has, string $tagId, string $contact, bool $perRow): array
    {
        $ws = $this->tenant->require();
        $sql = $perRow
            ? "exists (select 1 from inbox_conversations cv join inbox_conversation_tags t on t.conversation_id = cv.id where cv.workspace_id = ?::uuid and cv.contact_id = {$contact} and t.tag_id = ?::uuid)"
            : "coalesce({$contact} in (select cv.contact_id from inbox_conversation_tags t join inbox_conversations cv on cv.id = t.conversation_id where t.workspace_id = ?::uuid and t.tag_id = ?::uuid), false)";

        return [$has ? $sql : "not {$sql}", [$ws, $tagId]];
    }

    /**
     * `within_days`: the customer wrote in the last `$days` days; `before_days`: wrote, but not in the last `$days`
     * days; `never`: never wrote.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function lastMessage(string $op, ?int $days, string $contact, bool $perRow): array
    {
        $ws = $this->tenant->require();
        [$when, $bindings] = match ($op) {
            'within_days' => ['cv.last_inbound_at >= now() - make_interval(days => ?)', [$ws, (int) $days]],
            'before_days' => ['cv.last_inbound_at < now() - make_interval(days => ?)', [$ws, (int) $days]],
            default => ['cv.last_inbound_at is not null', [$ws]],
        };
        $sql = $perRow
            ? "exists (select 1 from inbox_conversations cv where cv.workspace_id = ?::uuid and cv.contact_id = {$contact} and {$when})"
            : "coalesce({$contact} in (select cv.contact_id from inbox_conversations cv where cv.workspace_id = ?::uuid and {$when}), false)";

        return [$op === 'never' ? "not {$sql}" : $sql, $bindings];
    }
}
