<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Inbox\Application\ConversationReader;
use Modules\Notifications\Domain\NotificationEvent;
use Modules\Orders\Application\OrderReader;

/**
 * "Your customer replied" and "this order needs a call" are often one thing: the customer's answer is what stops the
 * reminders and asks for the call. A person told about one of them is not told about the other for the same customer within
 * `trik.notifications.same_customer_minutes`. Call inside the transaction that writes the notification: the customer's
 * lock makes the two events, handled at the same moment by two workers, take turns.
 */
final class SameCustomer
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ConversationReader $conversations,
        private readonly OrderReader $orders,
    ) {}

    /** @param list<string> $contactIds */
    public function lock(array $contactIds): void
    {
        $contactIds = array_values(array_unique($contactIds));
        sort($contactIds); // always in the same order
        foreach ($contactIds as $id) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["notify-customer:{$this->tenant->require()}:{$id}"]);
        }
    }

    /**
     * Who was just told about the other event, per customer.
     *
     * @param  'customer_replied'|'order_needs_call'  $event  the other event
     * @param  list<string>  $userIds
     * @return array<string, true> "user|contact"
     */
    public function toldAbout(string $event, array $userIds): array
    {
        $minutes = (int) config('trik.notifications.same_customer_minutes', 5);
        if ($minutes < 1 || $userIds === []) {
            return [];
        }
        $recent = DB::table('notifications_items')->where('workspace_id', $this->tenant->require())->whereIn('user_id', array_values(array_unique($userIds)))
            ->where('event', $event)->where('created_at', '>=', now()->subMinutes($minutes))->whereNotNull('target_id')->limit(500)->get(['user_id', 'target_id']);
        if ($recent->isEmpty()) {
            return [];
        }
        /** @var list<string> $targets */
        $targets = array_values($recent->pluck('target_id')->map(fn (mixed $id): string => (string) $id)->unique()->all());
        $contacts = $event === NotificationEvent::ORDER_NEEDS_CALL
            ? array_map(fn ($o): string => $o->contactId, $this->orders->many($targets))
            : $this->conversations->contactsOf($targets);
        $told = [];
        foreach ($recent as $r) {
            if (isset($contacts[(string) $r->target_id])) {
                $told[$r->user_id.'|'.$contacts[(string) $r->target_id]] = true;
            }
        }

        return $told;
    }
}
