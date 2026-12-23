<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\Domain\NotificationEvent;

/**
 * "Your customer replied" (W64), to the teammate each conversation belongs to. One notification per conversation until
 * it is read: a customer who writes ten lines is one thing to look at, not ten.
 */
final class CustomerReplies
{
    public function __construct(private readonly TenantContext $tenant, private readonly Notifier $notifier) {}

    /** @param array<string, string> $assignees conversation id => the teammate it belongs to */
    public function notify(array $assignees): int
    {
        if ($assignees === []) {
            return 0;
        }
        $waiting = [];
        foreach (DB::table('notifications_items')->where('workspace_id', $this->tenant->require())->whereIn('user_id', array_values(array_unique($assignees)))
            ->where('kind', NotificationEvent::KINDS[NotificationEvent::CUSTOMER_REPLIED])->where('event', NotificationEvent::CUSTOMER_REPLIED)->whereNull('read_at')
            ->whereIn('target_id', array_keys($assignees))->get(['user_id', 'target_id']) as $r) {
            $waiting[$r->user_id.'|'.$r->target_id] = true;
        }

        $n = 0;
        foreach ($assignees as $conversationId => $userId) {
            if (! isset($waiting[$userId.'|'.$conversationId])) {
                $n += $this->notifier->notify(NotificationEvent::CUSTOMER_REPLIED, [$userId], ['conversation', (string) $conversationId], null);
            }
        }

        return $n;
    }
}
