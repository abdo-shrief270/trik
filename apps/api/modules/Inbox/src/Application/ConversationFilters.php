<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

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
 */
final class ConversationFilters
{
    /** The list's orders (`sort`), also a saved view's. */
    public const array SORTS = ['newest', 'oldest_waiting'];

    public const array KEYS = ['status', 'assignee', 'unread', 'tag', 'priority', 'snoozed', 'mentioned', 'q', 'team', 'overdue', 'number', 'channel', 'order'];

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
            $prefix.'assignee' => ['sometimes', 'string', 'max:36'],
            $prefix.'unread' => $flag,
            $prefix.'tag' => ['sometimes', 'uuid'],
            $prefix.'priority' => ['sometimes', 'string', 'max:40', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || array_diff(explode(',', $value), Priority::values()) !== []) {
                    $fail('Use priorities from: '.implode(', ', Priority::values()).' (comma-separated).');
                }
            }],
            $prefix.'snoozed' => ['sometimes', Rule::in(['exclude', 'only', 'include'])],
            $prefix.'mentioned' => $flag,
            $prefix.'q' => ['sometimes', 'string', 'min:2', 'max:100'],
            $prefix.'team' => ['sometimes', 'string', 'max:36'],
            $prefix.'overdue' => $flag,
            // the WhatsApp number the conversation is on (#267)
            $prefix.'number' => ['sometimes', 'uuid'],
            // the channels (WP26), comma-separated: whatsapp, messenger, instagram, webchat
            $prefix.'channel' => ['sometimes', 'string', 'max:60', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || array_diff(explode(',', $value), Channel::values()) !== []) {
                    $fail('Use channels from: '.implode(', ', Channel::values()).' (comma-separated).');
                }
            }],
            // the customer's open order (W1): `any`, `none`, or what it waits for
            $prefix.'order' => ['sometimes', Rule::in([self::NO_ORDER, ...OrderGroup::values()])],
            // the list only (not saved views): one contact's conversation, and blocked contacts (#72)
            $prefix.'contact_id' => ['sometimes', 'uuid'],
            $prefix.'blocked' => $flag,
        ];
    }

    /**
     * Checks what rules() can't: the assignee's shape.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function check(array $filters, string $field = 'assignee'): void
    {
        $assignee = is_string($filters['assignee'] ?? null) ? $filters['assignee'] : '';
        if ($assignee !== '' && ! in_array($assignee, ['me', 'unassigned'], true) && ! Str::isUuid($assignee)) {
            throw Problem::invalid([$field => ['Use "me", "unassigned" or a user id.']]);
        }
        $team = is_string($filters['team'] ?? null) ? $filters['team'] : '';
        if ($team !== '' && $team !== 'none' && ! Str::isUuid($team)) {
            throw Problem::invalid([str_replace('assignee', 'team', $field) => ['Use "none" or a team id.']]);
        }
    }

    /**
     * @param  Builder<Conversation>  $query
     * @param  array<string, mixed>  $filters  validated
     * @return Builder<Conversation>
     */
    public function apply(Builder $query, array $filters, string $userId): Builder
    {
        self::check($filters);
        $status = (string) ($filters['status'] ?? 'open');
        $assignee = (string) ($filters['assignee'] ?? '');
        $snoozed = (string) ($filters['snoozed'] ?? 'exclude');
        $priorities = isset($filters['priority']) && $filters['priority'] !== '' ? array_values(array_unique(explode(',', (string) $filters['priority']))) : [];
        $tag = isset($filters['tag']) && is_string($filters['tag']) ? $filters['tag'] : null;
        $team = is_string($filters['team'] ?? null) ? $filters['team'] : '';
        $text = isset($filters['q']) && is_string($filters['q']) ? trim($filters['q']) : '';

        $query
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($assignee === 'me', fn ($q) => $q->where('assignee_id', $userId))
            ->when($assignee === 'unassigned', fn ($q) => $q->whereNull('assignee_id'))
            ->when(Str::isUuid($assignee), fn ($q) => $q->where('assignee_id', $assignee))
            ->when(self::flag($filters['unread'] ?? null), fn ($q) => $q->where('unread_count', '>', 0))
            ->when($snoozed === 'exclude', fn ($q) => $q->whereNull('snoozed_until'))
            ->when($snoozed === 'only', fn ($q) => $q->whereNotNull('snoozed_until'))
            ->when($priorities !== [], fn ($q) => $q->whereIn('priority', $priorities))
            ->when($tag !== null, fn ($q) => $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('inbox_conversation_tags as ct')
                ->whereColumn('ct.conversation_id', 'inbox_conversations.id')->where('ct.tag_id', $tag)))
            ->when(self::flag($filters['mentioned'] ?? null), fn ($q) => $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('inbox_mentions as m')
                ->whereColumn('m.conversation_id', 'inbox_conversations.id')->where('m.user_id', $userId)))
            ->when($team === 'none', fn ($q) => $q->whereNull('team_id'))
            ->when(Str::isUuid($team), fn ($q) => $q->where('team_id', $team))
            ->when(self::flag($filters['overdue'] ?? null), fn ($q) => $q->whereNotNull('awaiting_since')->where('response_due_at', '<=', now()))
            ->when(is_string($filters['number'] ?? null) && Str::isUuid($filters['number']), fn ($q) => $q->where('number_id', $filters['number']))
            ->when(is_string($filters['channel'] ?? null) && $filters['channel'] !== '', fn ($q) => $q->whereIn('channel', array_values(array_intersect(explode(',', (string) $filters['channel']), Channel::values()))));

        $order = is_string($filters['order'] ?? null) ? $filters['order'] : '';
        if ($order !== '') {
            $this->byOrder($query, $order);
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
     * Conversations by their customer's open order (W1), also through the customer a Messenger, Instagram or website
     * chat person is linked to. Correlated `exists`: PostgreSQL reads the group once into a hash while it is small, and
     * probes each customer's own orders (orders_orders_contact_idx) when it isn't; `in (…)` had no way back once a shop's
     * open orders outgrew its memory (minutes at 400,000). Needs the permission to see orders: without it the answer
     * would tell who ordered.
     *
     * @param  Builder<Conversation>  $query
     */
    private function byOrder(Builder $query, string $order): void
    {
        if (! $this->orderRows->visible()) {
            throw Problem::forbidden('orders-not-visible', 'Filtering conversations by order needs permission to see orders.');
        }
        if ($order === OrderGroup::HighRisk->value && ! $this->orderRows->riskVisible()) {
            throw Problem::invalid(['order' => ['The refusal risk score is not on for this workspace.']]);
        }
        if ($order === self::NO_ORDER) {
            $query->whereNotExists($this->orders->ofContact(OrderGroup::Any, 'inbox_conversations.contact_id'))
                ->whereNotExists($this->identities->linkedWhere('inbox_conversations.identity_id', fn (string $contact) => $this->orders->ofContact(OrderGroup::Any, $contact)));

            return;
        }
        $group = OrderGroup::from($order);
        $query->where(fn ($q) => $q->whereExists($this->orders->ofContact($group, 'inbox_conversations.contact_id'))
            ->orWhereExists($this->identities->linkedWhere('inbox_conversations.identity_id', fn (string $contact) => $this->orders->ofContact($group, $contact))));
    }

    private static function flag(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }
}
