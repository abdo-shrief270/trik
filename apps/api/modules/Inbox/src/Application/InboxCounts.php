<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Cache\BriefAnswer;
use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Modules\Channels\Application\Comments;
use Modules\Channels\Domain\Channel;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\ConversationOrders;
use Modules\Orders\Domain\OrderGroup;

/**
 * The inbox's side panel in numbers (W1): the queues, each channel and WhatsApp number, each teammate, the order groups
 * and the open comments. Every number is the list's own under the same filter (ConversationFilters: open, not snoozed,
 * blocked customers left out), so a click shows as many rows as the number says.
 *
 * One entry per workspace, shared by the team and kept CACHE_SECONDS (what only one person sees, their mentions, has its
 * own); one request computes it, the others wait for that one. There is no push of its own: clients ask again on the events they already get (`conversation.updated`,
 * `order.updated`, `badges.updated`), and once more CACHE_SECONDS after the last one, for an answer kept from before it.
 */
final class InboxCounts
{
    public const int CACHE_SECONDS = 5;

    private const string NOBODY = '00000000-0000-0000-0000-000000000000';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ConversationFilters $filters,
        private readonly ConversationOrders $orders,
        private readonly Comments $comments,
    ) {}

    /** @return array<string, mixed> */
    public function forUser(string $userId): array
    {
        $ws = $this->tenant->require();
        $withOrders = Features::enabled('orders', $ws);

        /** @var array{open: int, unassigned: int, snoozed: int, assignees: array<string, int>, channels: array<string, int>, numbers: array<string, int>} $shared */
        $shared = BriefAnswer::remember("inbox:counts:{$ws}", self::CACHE_SECONDS, fn (): array => $this->conversations());
        $mentions = BriefAnswer::remember("inbox:counts:{$ws}:mentions:{$userId}", self::CACHE_SECONDS,
            fn (): int => $this->list(['mentioned' => true], $userId)->count());

        $groups = null;
        if ($withOrders && $this->orders->visible()) {
            /** @var array<string, int> $groups */
            $groups = BriefAnswer::remember("inbox:counts:{$ws}:orders", self::CACHE_SECONDS, fn (): array => $this->orderGroups());
            if (! $this->orders->riskVisible()) {
                unset($groups[OrderGroup::HighRisk->value]);
            }
        }

        return [
            'queues' => [
                'open' => $shared['open'],
                'mine' => $shared['assignees'][$userId] ?? 0,
                'unassigned' => $shared['unassigned'],
                'mentions' => $mentions,
                'snoozed' => $shared['snoozed'],
            ],
            'channels' => $shared['channels'],
            'numbers' => array_map(fn (string $id, int $n): array => ['number_id' => $id, 'count' => $n], array_keys($shared['numbers']), array_values($shared['numbers'])),
            'teammates' => array_map(fn (string $id, int $n): array => ['user_id' => $id, 'count' => $n], array_keys($shared['assignees']), array_values($shared['assignees'])),
            'orders' => $groups,
            'comments' => $this->comments->visible() && Gate::allows('channels.comments.view')
                ? BriefAnswer::remember("inbox:counts:{$ws}:comments", self::CACHE_SECONDS, fn (): int => $this->comments->openCount()) : null,
        ];
    }

    /** @return array{open: int, unassigned: int, snoozed: int, assignees: array<string, int>, channels: array<string, int>, numbers: array<string, int>} */
    private function conversations(): array
    {
        $out = ['open' => 0, 'unassigned' => 0, 'snoozed' => $this->list(['snoozed' => 'only'])->count(),
            'assignees' => [], 'channels' => array_fill_keys(Channel::values(), 0), 'numbers' => []];
        // one pass over the open conversations; the panel's groups are added up from it
        foreach ($this->list([])->toBase()->select(['assignee_id', 'channel', 'number_id'])->selectRaw('count(*) as n')
            ->groupBy('assignee_id', 'channel', 'number_id')->get() as $row) {
            $n = (int) $row->n;
            $out['open'] += $n;
            if ($row->assignee_id === null) {
                $out['unassigned'] += $n;
            } else {
                $out['assignees'][(string) $row->assignee_id] = ($out['assignees'][(string) $row->assignee_id] ?? 0) + $n;
            }
            $out['channels'][(string) $row->channel] = ($out['channels'][(string) $row->channel] ?? 0) + $n;
            if ($row->number_id !== null) {
                $out['numbers'][(string) $row->number_id] = ($out['numbers'][(string) $row->number_id] ?? 0) + $n;
            }
        }

        return $out;
    }

    /** @return array<string, int> conversations per order group */
    private function orderGroups(): array
    {
        $out = [];
        foreach (OrderGroup::cases() as $group) {
            $out[$group->value] = $group === OrderGroup::HighRisk && ! $this->orders->riskVisible() ? 0 : $this->list(['order' => $group->value])->count();
        }

        return $out;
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
