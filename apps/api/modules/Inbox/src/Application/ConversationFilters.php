<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Http\CommaList;
use App\Support\Http\Problem;
use App\Support\Http\QueryFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Channels\Application\Identities;
use Modules\Channels\Domain\Channel;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Domain\Priority;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\ConversationOrders;
use Modules\Orders\Application\OrderGroups;
use Modules\Orders\Domain\OrderGroup;

/**
 * The inbox list's filters (#57), shared by the list and saved views: status, assignee (me, unassigned, someone),
 * unread, tag, priority, snoozed (hidden by default), mentioned (a note mentions me), the search (#69), the team (#84:
 * a team id or `none`), overdue (#231: a person still has to answer and the response target passed) and order (W1); in the list
 * only, contact_id and blocked (blocked contacts are hidden by default, #72).
 *
 * assignee, tag, priority, team, number, channel and order take several values, comma-separated: any of them within one
 * filter, all the filters together. The words among them (me, unassigned, none) are values like the others: `me,unassigned`
 * is mine or nobody's. `me` is whoever asks, in a saved view too. `number` and `channel` are one filter to a person (where
 * it was written): a number chooses among the WhatsApp conversations and leaves the other channels asked for alone.
 */
final class ConversationFilters
{
    /** The list's orders (`sort`), also a saved view's. */
    public const array SORTS = ['newest', 'oldest_waiting'];

    public const array KEYS = ['status', 'assignee', 'unread', 'tag', 'priority', 'snoozed', 'mentioned', 'q', 'team', 'overdue', 'number', 'channel', 'order'];

    /** The filters the side panel has a number for each value of (InboxCounts::filtered). */
    public const array COUNTED = ['assignee', 'number', 'channel', 'order'];

    /** The `order` filter: no open order, any open order, or one in a group (Orders' OrderGroup). */
    public const string NO_ORDER = 'none';

    public function __construct(
        private readonly ConversationSearch $search,
        private readonly ContactDirectory $contacts,
        private readonly OrderGroups $orders,
        private readonly ConversationOrders $orderRows,
        private readonly Identities $identities,
    ) {}

    /** @return array<string, mixed> validation rules */
    public static function rules(string $prefix = '', bool $json = false): array
    {
        $flag = $json ? ['sometimes', 'boolean'] : QueryFlag::rules();

        return [
            $prefix.'status' => ['sometimes', Rule::in(['open', 'closed', 'all'])],
            $prefix.'assignee' => CommaList::rules(fn (string $v): bool => in_array($v, ['me', 'unassigned'], true) || Str::isUuid($v), '"me", "unassigned" or a user id'),
            $prefix.'unread' => $flag,
            $prefix.'tag' => CommaList::rules(Str::isUuid(...), 'a tag id'),
            $prefix.'priority' => ['sometimes', 'string', 'max:40', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || array_diff(explode(',', $value), Priority::values()) !== []) {
                    $fail('Use priorities from: '.implode(', ', Priority::values()).' (comma-separated).');
                }
            }],
            $prefix.'snoozed' => ['sometimes', Rule::in(['exclude', 'only', 'include'])],
            $prefix.'mentioned' => $flag,
            $prefix.'q' => ['sometimes', 'string', 'min:2', 'max:100', 'not_regex:/\x00/'], // PostgreSQL's text and jsonb have no NUL
            $prefix.'team' => CommaList::rules(fn (string $v): bool => $v === 'none' || Str::isUuid($v), '"none" or a team id'),
            $prefix.'overdue' => $flag,
            // the WhatsApp numbers the conversation is on (#267)
            $prefix.'number' => CommaList::rules(Str::isUuid(...), 'a number id'),
            // the channels (WP26), comma-separated: whatsapp, messenger, instagram, webchat
            $prefix.'channel' => ['sometimes', 'string', 'max:60', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || array_diff(explode(',', $value), Channel::values()) !== []) {
                    $fail('Use channels from: '.implode(', ', Channel::values()).' (comma-separated).');
                }
            }],
            // the customer's open order (W1): `any`, `none`, or what it waits for
            $prefix.'order' => CommaList::rules(fn (string $v): bool => $v === self::NO_ORDER || OrderGroup::tryFrom($v) !== null, 'values from: '.implode(', ', [self::NO_ORDER, ...OrderGroup::values()])),
            // the list only (not saved views): one contact's conversation, and blocked contacts (#72)
            $prefix.'contact_id' => ['sometimes', 'uuid'],
            $prefix.'blocked' => $flag,
        ];
    }

    /**
     * @param  Builder<Conversation>  $query
     * @param  array<string, mixed>  $filters  validated
     * @return Builder<Conversation>
     */
    public function apply(Builder $query, array $filters, string $userId): Builder
    {
        $status = (string) ($filters['status'] ?? 'open');
        $snoozed = (string) ($filters['snoozed'] ?? 'exclude');
        $priorities = CommaList::values($filters['priority'] ?? null);
        $tags = CommaList::values($filters['tag'] ?? null);
        $teams = array_map(fn (string $v): ?string => $v === 'none' ? null : $v, CommaList::values($filters['team'] ?? null));
        $numbers = CommaList::values($filters['number'] ?? null);
        $channels = CommaList::values($filters['channel'] ?? null);
        $text = isset($filters['q']) && is_string($filters['q']) ? trim($filters['q']) : '';

        $query
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(self::flag($filters['unread'] ?? null), fn ($q) => $q->where('unread_count', '>', 0))
            ->when($snoozed === 'exclude', fn ($q) => $q->whereNull('snoozed_until'))
            ->when($snoozed === 'only', fn ($q) => $q->whereNotNull('snoozed_until'))
            ->when($priorities !== [], fn ($q) => $q->whereIn('priority', $priorities))
            ->when($tags !== [], fn ($q) => $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('inbox_conversation_tags as ct')
                ->whereColumn('ct.conversation_id', 'inbox_conversations.id')->whereIn('ct.tag_id', $tags)))
            ->when(self::flag($filters['mentioned'] ?? null), fn ($q) => $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('inbox_mentions as m')
                ->whereColumn('m.conversation_id', 'inbox_conversations.id')->where('m.user_id', $userId)))
            ->when(self::flag($filters['overdue'] ?? null), fn ($q) => $q->whereNotNull('awaiting_since')->where('response_due_at', '<=', now()))
            ->when($channels !== [] && $numbers === [], fn ($q) => $q->whereIn('channel', $channels))
            ->when($numbers !== [], fn ($q) => $q->where(fn ($w) => $w->whereIn('number_id', $numbers)
                ->when(self::besideWhatsApp($channels) !== [], fn ($o) => $o->orWhereIn('channel', self::besideWhatsApp($channels)))));

        self::oneOf($query, 'assignee_id', self::people($filters, $userId));
        self::oneOf($query, 'team_id', $teams);
        $orders = CommaList::values($filters['order'] ?? null);
        if ($orders !== []) {
            $this->byOrder($query, $orders);
        }

        if ($text !== '') {
            // customers (WhatsApp), and the people of the other channels by name or through their linked customer
            $contactIds = $this->search->contactIds($text);
            $peopleIds = $this->search->peopleIds($text, $contactIds);
            $query->where(fn ($q) => $q->whereIn('contact_id', $contactIds)->when($peopleIds !== [], fn ($w) => $w->orWhereIn('identity_id', $peopleIds)));
        }

        // blocked contacts (#72) stay out of the list unless asked for (blocked=1) or named (contact_id)
        $contact = isset($filters['contact_id']) && is_string($filters['contact_id']) ? $filters['contact_id'] : null;
        if ($contact !== null) {
            $query->where('contact_id', $contact);
        }
        if (self::flag($filters['blocked'] ?? null)) {
            $query->whereIn('contact_id', $this->contacts->blockedIds());
        } elseif ($contact === null) {
            // conversations of other channels have no contact (WP26): they stay in the list
            $query->where(fn ($q) => $q->whereNull('contact_id')->orWhereNotIn('contact_id', $this->contacts->blockedIds()));
        }

        return $query;
    }

    /**
     * The same three filters as apply() on a conversation already read: which of `assignee`, `place` (the number and the
     * channel) and `order` it doesn't pass. The panel's numbers are added up from it, so both must agree (a test
     * compares every number with the list).
     *
     * @param  array<string, mixed>  $filters  validated
     * @param  array<string, mixed>  $row  assignee_id, channel, number_id and a yes or no per order group
     * @return list<'assignee'|'place'|'order'>
     */
    public static function missed(array $filters, string $userId, array $row): array
    {
        $people = self::people($filters, $userId);
        $numbers = array_map(strtolower(...), CommaList::values($filters['number'] ?? null)); // as the database writes them
        $channels = CommaList::values($filters['channel'] ?? null);
        $orders = CommaList::values($filters['order'] ?? null);
        $place = match (true) {
            $numbers !== [] => in_array($row['number_id'], $numbers, true) || in_array($row['channel'], self::besideWhatsApp($channels), true),
            $channels !== [] => in_array($row['channel'], $channels, true),
            default => true,
        };
        $order = $orders === [] || array_filter($orders, fn (string $o): bool => $o === self::NO_ORDER ? ! (bool) $row[OrderGroup::Any->value] : (bool) $row[$o]) !== [];

        return [
            ...($people !== [] && ! in_array($row['assignee_id'], $people, true) ? ['assignee'] : []),
            ...($place ? [] : ['place']),
            ...($order ? [] : ['order']),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string|null> whose conversations: ids, null for nobody's
     */
    private static function people(array $filters, string $userId): array
    {
        return array_map(fn (string $v): ?string => match ($v) {
            'me' => $userId, 'unassigned' => null, default => strtolower($v),
        }, CommaList::values($filters['assignee'] ?? null));
    }

    /**
     * @param  list<string>  $channels
     * @return list<string>
     */
    private static function besideWhatsApp(array $channels): array
    {
        return array_values(array_diff($channels, [Channel::WhatsApp->value]));
    }

    /**
     * One of these values, null among them for "nobody" or "none"; no values: not filtered.
     *
     * @param  Builder<Conversation>  $query
     * @param  list<string|null>  $values
     */
    private static function oneOf(Builder $query, string $column, array $values): void
    {
        $ids = array_values(array_unique(array_filter($values, fn (?string $v): bool => $v !== null)));
        if ($values === []) {
            return;
        }
        if (! in_array(null, $values, true)) {
            $query->whereIn($column, $ids);
        } elseif ($ids === []) {
            $query->whereNull($column);
        } else {
            $query->where(fn ($q) => $q->whereNull($column)->orWhereIn($column, $ids));
        }
    }

    /**
     * Conversations by their customer's open order (W1), also through the customer a Messenger, Instagram or website
     * chat person is linked to. Correlated `exists`: PostgreSQL reads the group once into a hash while it is small, and
     * probes each customer's own orders (orders_orders_contact_idx) when it isn't; `in (…)` had no way back once a shop's
     * open orders outgrew its memory (minutes at 400,000). Several groups are one `exists`, not one each. Needs the
     * permission to see orders: without it the answer would tell who ordered; checked for every value before anything else.
     *
     * @param  Builder<Conversation>  $query
     * @param  non-empty-list<string>  $values  groups, and NO_ORDER
     */
    private function byOrder(Builder $query, array $values): void
    {
        $this->checkOrders($values);
        $groups = array_map(OrderGroup::from(...), array_values(array_diff($values, [self::NO_ORDER])));
        $query->where(function ($q) use ($values, $groups): void {
            if (in_array(self::NO_ORDER, $values, true)) {
                $q->where(fn ($none) => $none->whereNotExists($this->orders->ofContact([OrderGroup::Any], 'inbox_conversations.contact_id'))
                    ->whereNotExists($this->identities->linkedWhere('inbox_conversations.identity_id', fn (string $contact) => $this->orders->ofContact([OrderGroup::Any], $contact))));
            }
            if ($groups !== []) {
                $q->orWhereExists($this->orders->ofContact($groups, 'inbox_conversations.contact_id'))
                    ->orWhereExists($this->identities->linkedWhere('inbox_conversations.identity_id', fn (string $contact) => $this->orders->ofContact($groups, $contact)));
            }
        });
    }

    /**
     * May the current person ask the list with these filters (a view somebody shared)?
     *
     * @param  array<string, mixed>  $filters
     */
    public function usable(array $filters): bool
    {
        try {
            $this->checkOrders(CommaList::values($filters['order'] ?? null));
        } catch (Problem) {
            return false;
        }

        return true;
    }

    /**
     * May the current person filter by these order groups? Every value counts.
     *
     * @param  list<string>  $values
     */
    public function checkOrders(array $values): void
    {
        if ($values === []) {
            return;
        }
        if (! $this->orderRows->visible()) {
            throw Problem::forbidden('orders-not-visible', 'Filtering conversations by order needs permission to see orders.');
        }
        if (in_array(OrderGroup::HighRisk->value, $values, true) && ! $this->orderRows->riskVisible()) {
            throw Problem::invalid(['order' => ['The refusal risk score is not on for this workspace.']]);
        }
    }

    private static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }
}
