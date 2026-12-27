<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Cache\BriefAnswer;
use App\Support\Http\CommaList;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Channels\Application\Comments;
use Modules\Channels\Application\Identities;
use Modules\Channels\Domain\Channel;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\ConversationOrders;
use Modules\Orders\Application\OrderGroups;
use Modules\Orders\Domain\OrderGroup;
use stdClass;

/**
 * The inbox's side panel in numbers (W1): the queues, each channel and WhatsApp number, each teammate, the order groups
 * and the open comments. Every number is the list's own under the same filter (ConversationFilters: open, not snoozed,
 * blocked customers left out), so a click shows as many rows as the number says.
 *
 * One entry per workspace, shared by the team and kept CACHE_SECONDS (what only one person sees, their mentions, has its
 * own); one request computes it, the others wait for that one.
 *
 * With filters (the list's own), the channels, numbers, teammates and order groups follow them: each group under all the
 * others' filters but not its own, so ticking a second box never empties its group, and `total` is the list itself. The
 * queues and the comments stay as they are: they are another list each. One pass whatever is ticked (rows()).
 *
 * There is no push of its own: clients ask again on the events they already get (`conversation.updated`,
 * `order.updated`, `badges.updated`), and once more CACHE_SECONDS after the last one, for an answer kept from before it.
 *
 * @phpstan-type Numbers array{total: int, partial: bool, unassigned: int, assignees: array<string, int>, channels: array<string, int>, numbers: array<string, int>, orders: array<string, int>}
 */
final class InboxCounts
{
    public const int CACHE_SECONDS = 5;

    /** The numbers under a set of filters live longer: every set is one more to compute. */
    public const int FILTERED_SECONDS = 10;

    /** The most conversations one filtered answer reads; beyond it the numbers are "at least" (`partial`). */
    public const int MAX_READ = 50000;

    private const string NOBODY = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ConversationFilters $filters,
        private readonly ConversationOrders $orders,
        private readonly Comments $comments,
        private readonly Identities $identities,
        private readonly OrderGroups $groups,
        private readonly InboxLimits $limits,
    ) {}

    /**
     * What was really asked for: without the filters that say what the list does by itself, each list of values in one
     * order. Empty: the whole panel's shared numbers.
     *
     * @param  array<string, mixed>  $data  validated (the list's query)
     * @return array<string, mixed>
     */
    public static function chosen(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (in_array($key, ['assignee', 'tag', 'priority', 'team', 'number', 'channel', 'order'], true)) {
                $values = CommaList::values($value);
                sort($values);
                $value = implode(',', $values);
            } elseif (in_array($key, ['unread', 'mentioned', 'overdue', 'blocked'], true)) {
                $value = in_array($value, [true, 1, '1', 'true'], true);
            }
            if ($value !== '' && $value !== false && $value !== (['status' => 'open', 'snoozed' => 'exclude', 'sort' => 'newest'][$key] ?? null)) {
                $out[$key] = $value;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $filters  chosen()
     * @return array<string, mixed>
     */
    public function forUser(string $userId, array $filters = []): array
    {
        $this->filters->checkOrders(CommaList::values($filters['order'] ?? null));
        $ws = $this->tenant->require();

        /** @var Numbers $whole */
        $whole = BriefAnswer::remember("inbox:panel:{$ws}", self::CACHE_SECONDS, fn (): array => $this->numbers([], self::NOBODY, null));
        $snoozed = BriefAnswer::remember("inbox:panel:{$ws}:snoozed", self::CACHE_SECONDS, fn (): int => $this->list(['snoozed' => 'only'])->count());
        $mentions = BriefAnswer::remember("inbox:panel:{$ws}:mentions:{$userId}", self::CACHE_SECONDS,
            fn (): int => $this->list(['mentioned' => true], $userId)->count());
        $list = $filters === [] ? $whole : $this->filtered($filters, $userId);

        $orders = $this->orders->visible() ? $list['orders'] : null;
        if (! $this->orders->riskVisible()) {
            unset($orders[OrderGroup::HighRisk->value]);
        }

        return [
            'queues' => [
                'open' => $whole['total'],
                'mine' => $whole['assignees'][$userId] ?? 0,
                'unassigned' => $whole['unassigned'],
                'mentions' => $mentions,
                'snoozed' => $snoozed,
            ],
            'total' => $list['total'],
            'partial' => $list['partial'],
            'channels' => $list['channels'],
            'numbers' => array_map(fn (string $id, int $n): array => ['number_id' => $id, 'count' => $n], array_keys($list['numbers']), array_values($list['numbers'])),
            'teammates' => array_map(fn (string $id, int $n): array => ['user_id' => $id, 'count' => $n], array_keys($list['assignees']), array_values($list['assignees'])),
            'orders' => $orders,
            'comments' => $this->comments->visible() && Gate::allows('channels.comments.view')
                ? BriefAnswer::remember("inbox:panel:{$ws}:comments", self::CACHE_SECONDS, fn (): int => $this->comments->openCount()) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Numbers
     */
    private function filtered(array $filters, string $userId): array
    {
        // what depends on who asks: their own conversations and mentions, and the search (who sees phones finds more)
        $own = in_array('me', CommaList::values($filters['assignee'] ?? null), true) || isset($filters['mentioned']) || isset($filters['q']) ? $userId : '';
        $ws = $this->tenant->require();

        /** @var Numbers */
        return BriefAnswer::remember("inbox:panel:{$ws}:filtered:".hash('xxh128', serialize([$filters, $own])), self::FILTERED_SECONDS, function () use ($filters, $userId, $ws): array {
            if (isset($filters['q'])) {
                $this->limits->hit('counts-search', $ws, $userId, InboxLimits::SEARCHES_PER_MINUTE);
            }

            return $this->numbers($filters, $userId, self::MAX_READ);
        });
    }

    /**
     * The numbers under these filters, from one grouped read: the filters without a number of their own (the queue, tags,
     * teams, the search…) choose the conversations; the rest are applied to the groups here, so nothing is asked per
     * person, number or order group. Who may see the orders' part is checked by the caller, on every answer.
     *
     * @param  array<string, mixed>  $filters
     * @param  int|null  $most  the most conversations read
     * @return Numbers
     */
    private function numbers(array $filters, string $userId, ?int $most): array
    {
        $out = ['total' => 0, 'partial' => false, 'unassigned' => 0, 'assignees' => [], 'channels' => array_fill_keys(Channel::values(), 0), 'numbers' => [], 'orders' => array_fill_keys(OrderGroup::values(), 0)];
        $read = 0;
        foreach ($this->rows($filters, $userId, $most) as $row) {
            $n = (int) $row['n'];
            $read += $n;
            // counted for a group when nothing but that group's own filter leaves it out
            $missed = ConversationFilters::missed($filters, $userId, $row);
            $for = fn (string $own): bool => array_diff($missed, [$own]) === [];
            if ($missed === []) {
                $out['total'] += $n;
            }
            if ($for('assignee')) {
                $who = (string) $row['assignee_id'];
                $who === '' ? $out['unassigned'] += $n : $out['assignees'][$who] = ($out['assignees'][$who] ?? 0) + $n;
            }
            if ($for('place')) {
                $out['channels'][(string) $row['channel']] += $n;
                if ($row['number_id'] !== null) {
                    $out['numbers'][(string) $row['number_id']] = ($out['numbers'][(string) $row['number_id']] ?? 0) + $n;
                }
            }
            if ($for('order')) {
                foreach (OrderGroup::values() as $group) {
                    $out['orders'][$group] += (bool) $row[$group] ? $n : 0;
                }
            }
        }
        $out['partial'] = $most !== null && $read >= $most;

        return $out;
    }

    /**
     * Conversations by who has them, the channel, the number, and which order groups their customer is in.
     *
     * The customers' open orders are put beside the conversations and sorted by customer, not joined: a join (or a probe per
     * customer) is as fast when the planner guesses well, but under row-level security it doesn't always, and then reads
     * every open order once per conversation (39 seconds instead of 40 ms at 10,000 conversations and 8,300 open
     * orders). One sort costs the same whatever it guesses.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function rows(array $filters, string $userId, ?int $most): array
    {
        $list = $this->list(array_diff_key($filters, array_flip(ConversationFilters::COUNTED)), $userId)
            ->when(($filters['sort'] ?? null) === 'oldest_waiting', fn ($q) => $q->whereNotNull('awaiting_since'))
            ->toBase()->select(['contact_id', 'identity_id', 'assignee_id', 'channel', 'number_id'])->when($most !== null, fn ($q) => $q->limit($most));

        $conversations = DB::query()->fromSub($list, 'c')->leftJoinSub($this->identities->linked(), 'i', 'i.id', '=', 'c.identity_id')
            ->selectRaw('true as conversation, coalesce(c.contact_id, i.contact_id) as customer, c.assignee_id, c.channel, c.number_id');
        $orders = DB::query()->fromSub($this->groups->open(), 'o')->selectRaw('false, contact_id, null, null, null');
        $marked = DB::query()->select(['conversation', 'assignee_id', 'channel', 'number_id']);
        foreach (OrderGroup::cases() as $group) {
            $conversations->selectRaw("null::boolean as \"{$group->value}\"");
            $orders->selectRaw("\"{$group->value}\"");
            $marked->selectRaw("bool_or(\"{$group->value}\") over (partition by customer) as \"{$group->value}\"");
        }
        $marked->fromSub($conversations->unionAll($orders), 'b');

        $by = ['assignee_id', 'channel', 'number_id', ...OrderGroup::values()];
        $rows = DB::query()->fromSub($marked, 'm')->where('conversation', true)->select($by)->selectRaw('count(*) as n')->groupBy($by)->get()->all();

        return array_values(array_map(fn (stdClass $r): array => get_object_vars($r), $rows));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Conversation>
     */
    private function list(array $filters, string $userId = self::NOBODY): Builder
    {
        return $this->filters->apply(Conversation::query(), $filters, $userId);
    }
}
