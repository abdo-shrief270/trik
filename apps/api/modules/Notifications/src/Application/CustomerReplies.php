<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\ConversationReader;
use Modules\Notifications\Domain\NotificationEvent;

/**
 * "Your customer replied" (W64), to the teammate each conversation belongs to. One notification per conversation until
 * it is read: a customer who writes ten lines is one thing to look at, not ten. Nothing for someone just told that this
 * customer's order needs a call (SameCustomer).
 */
final class CustomerReplies
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Notifier $notifier,
        private readonly SameCustomer $same,
        private readonly ConversationReader $conversations,
    ) {}

    /** @param array<string, string> $assignees conversation id => the teammate it belongs to */
    public function notify(array $assignees): int
    {
        if ($assignees === []) {
            return 0;
        }
        /** @var list<string> $ids */
        $ids = array_map('strval', array_keys($assignees));
        $contacts = $this->conversations->contactsOf($ids);

        return DB::transaction(function () use ($assignees, $contacts): int {
            $this->same->lock(array_values($contacts));

            return $this->write($assignees, $contacts, $this->same->toldAbout(NotificationEvent::ORDER_NEEDS_CALL, array_values($assignees)));
        });
    }

    /**
     * @param  array<string, string>  $assignees
     * @param  array<string, string>  $contacts  conversation id => its customer
     * @param  array<string, true>  $told  "user|contact"
     */
    private function write(array $assignees, array $contacts, array $told): int
    {
        $waiting = [];
        foreach (DB::table('notifications_items')->where('workspace_id', $this->tenant->require())->whereIn('user_id', array_values(array_unique($assignees)))
            ->where('kind', NotificationEvent::KINDS[NotificationEvent::CUSTOMER_REPLIED])->where('event', NotificationEvent::CUSTOMER_REPLIED)->whereNull('read_at')
            ->whereIn('target_id', array_keys($assignees))->get(['user_id', 'target_id']) as $r) {
            $waiting[$r->user_id.'|'.$r->target_id] = true;
        }

        $n = 0;
        foreach ($assignees as $conversationId => $userId) {
            if (! isset($waiting[$userId.'|'.$conversationId]) && ! isset($told[$userId.'|'.($contacts[$conversationId] ?? '-')])) {
                $n += $this->notifier->notify(NotificationEvent::CUSTOMER_REPLIED, [$userId], ['conversation', (string) $conversationId], null);
            }
        }

        return $n;
    }
}
