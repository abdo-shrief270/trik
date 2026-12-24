<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Support\Events\IntegrationEvent;
use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Campaigns\Application\CampaignDirectory;
use Modules\Contacts\Application\Events\TaskReminded;
use Modules\Inbox\Application\ConversationReader;
use Modules\Inbox\Application\Events\AssignedCustomersWrote;
use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Inbox\Application\Events\MentionsCreated;
use Modules\Notifications\Application\Jobs\NotifyCustomerReplies;
use Modules\Notifications\Domain\NotificationEvent;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Application\Events\OrderDepositPaid;
use Modules\Orders\Application\Events\OrderNeedsCall;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\WhatsApp\Application\Events\TemplatesApproved;

/**
 * Where notifications come from (W64):
 *  - mentioned: Inbox's MentionsCreated, inside the note's transaction (a set-based insert, documented in the README);
 *  - assigned: Inbox's ConversationAssigned to a new assignee (a person or the automatic assignment), in its transaction;
 *  - delivery_failed: Orders' OrderDeliveryChanged to a failed attempt, to the order's owner (after commit);
 *  - order_refused: the same event to "returned"; order_needs_call: Orders' OrderNeedsCall; deposit_paid: Orders'
 *    OrderDepositPaid: to the order's owner, or without one to whoever has the customer's conversation (after commit);
 *  - customer_replied: Inbox's CustomersWrote (WhatsApp) and AssignedCustomersWrote (the other channels), to each conversation's assignee, on the queue (the webhook path);
 *    a person told about one of order_needs_call and customer_replied isn't told about the other for the same customer
 *    within a few minutes (SameCustomer);
 *  - template_approved: WhatsApp's TemplatesApproved, to whoever made the template (after commit);
 *  - task_due: Contacts' TaskReminded, a follow-up task's reminder time came: to its owner (after commit);
 *  - campaign_finished: a campaign completed or failed (the `campaign.*` integration event), to whoever made it.
 */
final class Listeners
{
    public function __construct(private readonly Notifier $notifier, private readonly TenantContext $tenant) {}

    public function mentionsCreated(MentionsCreated $e): void
    {
        $this->in($e->workspaceId, fn (): int => $this->notifier->notify(NotificationEvent::MENTIONED, $e->userIds, ['conversation', $e->conversationId], $e->authorId, ['note_id' => $e->noteId]));
    }

    public function conversationAssigned(ConversationAssigned $e): void
    {
        if ($e->assigneeId === null || $e->assigneeId === $e->previousAssigneeId) {
            return;
        }
        $this->in($e->workspaceId, fn (): int => $this->notifier->notify(NotificationEvent::ASSIGNED, [$e->assigneeId], ['conversation', $e->conversationId], $e->actorId, [
            'source' => $e->source, 'reason' => $e->reason,
        ]));
    }

    public function deliveryChanged(OrderDeliveryChanged $e): void
    {
        if ($e->status === DeliveryStatus::Returned) {
            $this->aboutOrder(NotificationEvent::ORDER_REFUSED, $e->workspaceId, $e->orderId, $e->actorId, []);

            return;
        }
        if ($e->status !== DeliveryStatus::FailedAttempt) {
            return;
        }
        $this->safely($e->workspaceId, function () use ($e): int {
            $owner = app(OrderReader::class)->find($e->orderId)?->ownerId;

            return $owner === null ? 0 : $this->notifier->notify(NotificationEvent::DELIVERY_FAILED, [$owner], ['order', $e->orderId], null, ['status' => $e->status->value]);
        });
    }

    public function orderNeedsCall(OrderNeedsCall $e): void
    {
        $this->aboutOrder(NotificationEvent::ORDER_NEEDS_CALL, $e->workspaceId, $e->orderId, $e->actorId, ['reason' => $e->reason]);
    }

    public function depositPaid(OrderDepositPaid $e): void
    {
        $this->aboutOrder(NotificationEvent::DEPOSIT_PAID, $e->workspaceId, $e->orderId, $e->actorId, ['amount' => $e->amount, 'currency' => $e->currency]);
    }

    /** On the webhook path: no query and, unless a conversation of the batch belongs to someone, no job either. */
    public function customersWrote(CustomersWrote $e): void
    {
        $this->customerReplied($e->workspaceId, $e->assignees);
    }

    /** The same for Messenger, Instagram and the website chat. */
    public function assignedCustomersWrote(AssignedCustomersWrote $e): void
    {
        $this->customerReplied($e->workspaceId, $e->assignees);
    }

    /** @param array<string, string> $assignees conversation id => the teammate it belongs to */
    private function customerReplied(string $workspaceId, array $assignees): void
    {
        if ($assignees !== [] && Features::enabled('notifications', $workspaceId)) {
            $this->safely($workspaceId, function () use ($assignees): int {
                NotifyCustomerReplies::dispatch($assignees);

                return 0;
            });
        }
    }

    public function templatesApproved(TemplatesApproved $e): void
    {
        $this->safely($e->workspaceId, function () use ($e): int {
            $told = [];
            foreach ($e->templates as $t) {
                // the same template on two numbers of the WABA is one piece of news
                $key = $t['created_by'].'|'.$t['name'].'|'.$t['language'];
                if ($t['created_by'] !== null && ! isset($told[$key])) {
                    $told[$key] = $this->notifier->notify(NotificationEvent::TEMPLATE_APPROVED, [$t['created_by']], ['template', $t['id']], null, ['template_name' => $t['name'], 'language' => $t['language']]);
                }
            }

            return array_sum($told);
        });
    }

    public function taskReminded(TaskReminded $e): void
    {
        $this->safely($e->workspaceId, fn (): int => $this->notifier->notify(NotificationEvent::TASK_DUE, [$e->ownerId], ['task', $e->taskId], null));
    }

    public function integrationEvent(IntegrationEvent $e): void
    {
        if (! in_array($e->type, ['campaign.completed', 'campaign.failed'], true)) {
            return;
        }
        $id = $e->data['campaign']['id'] ?? null;
        if (! is_string($id)) {
            return;
        }
        $this->safely($e->workspaceId, function () use ($e, $id): int {
            $creator = app(CampaignDirectory::class)->names([$id])[$id]['created_by'] ?? null;

            return $creator === null ? 0 : $this->notifier->notify(NotificationEvent::CAMPAIGN_FINISHED, [$creator], ['campaign', $id], null, [
                'status' => $e->type === 'campaign.completed' ? 'completed' : 'failed',
            ]);
        });
    }

    /**
     * To the order's owner, or without one to whoever has the customer's open conversation; nobody when neither.
     *
     * @param  array<string, scalar|null>  $data
     */
    private function aboutOrder(string $event, string $workspaceId, string $orderId, ?string $actorId, array $data): void
    {
        $this->safely($workspaceId, function () use ($event, $orderId, $actorId, $data): int {
            $order = Features::enabled('notifications', $this->tenant->require()) ? app(OrderReader::class)->find($orderId) : null;
            $person = $order === null ? null : ($order->ownerId ?? app(ConversationReader::class)->assigneeForContact($order->contactId));

            if ($order === null || $person === null) {
                return 0;
            }
            $notify = fn (): int => $this->notifier->notify($event, [$person], ['order', $orderId], $actorId, $data);
            if ($event !== NotificationEvent::ORDER_NEEDS_CALL) {
                return $notify();
            }

            // the reply that asked for the call may just have told them (SameCustomer)
            return DB::transaction(function () use ($order, $person, $notify): int {
                $same = app(SameCustomer::class);
                $same->lock([$order->contactId]);

                return isset($same->toldAbout(NotificationEvent::CUSTOMER_REPLIED, [$person])[$person.'|'.$order->contactId]) ? 0 : $notify();
            });
        });
    }

    /** After commit: best effort, a failure is reported and never reaches the caller (the change is done). */
    private function safely(string $workspaceId, callable $fn): void
    {
        try {
            $this->in($workspaceId, $fn);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @param callable(): int $fn */
    private function in(string $workspaceId, callable $fn): void
    {
        $this->tenant->id() === $workspaceId ? $fn() : $this->tenant->run($workspaceId, $fn);
    }
}
