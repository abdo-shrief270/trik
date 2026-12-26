<?php

declare(strict_types=1);

namespace Modules\Developer\Application;

use App\Support\Events\IntegrationEvent;
use App\Support\Queue\BatchJobs;
use App\Support\Tenancy\TenantContext;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Developer\Infrastructure\Models\ApiKey;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;
use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\Orders\Application\Events\OrderChanged;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\PublicOrder;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Domain\Direction;
use Modules\Workspaces\Application\Events\WorkspaceTransferred;

/**
 * Turns what happens in Trik into webhook events (#285, #208). Every one is queued after the change commits (never for
 * a rolled-back change), and only when an active subscription wants it (Webhooks::wants: one cached read, nothing at
 * all while `developer_api` is off), so the inbound hot path pays nothing for workspaces without webhooks.
 *
 * Sources: the modules' own events (orders, conversations, messages) and IntegrationEvent for the rest (contacts,
 * conversation closed, campaigns, automation runs). The outbox (#29, #567) can take EventPublisher's place without
 * changing this.
 */
final class Listeners
{
    public function __construct(
        private readonly Webhooks $webhooks,
        private readonly OrderReader $orders,
        private readonly ContactDirectory $contacts,
        private readonly TenantContext $tenant,
        private readonly ApiKeys $keys,
        private readonly BatchJobs $batch,
    ) {}

    /**
     * A workspace moved to another organization without its people (#373, `memberships: remove`): the keys and webhooks
     * the previous owners set up would keep reading and receiving its data, so the keys are revoked (their hooks go with
     * them) and the remaining webhooks are switched off. The new owner creates their own.
     */
    public function workspaceTransferred(WorkspaceTransferred $e): void
    {
        if ($e->memberships !== 'remove') {
            return;
        }
        $this->tenant->run($e->workspaceId, function () use ($e): void {
            foreach (ApiKey::query()->whereNull('revoked_at')->get() as $key) {
                $this->keys->revoke($key, $e->actorId);
            }
            foreach (WebhookSubscription::query()->where('active', true)->get() as $sub) {
                $this->webhooks->disable($sub, 'workspace_transferred');
            }
        });
    }

    public function orderChanged(OrderChanged $e): void
    {
        $event = match ($e->change) {
            'created' => 'order.created',
            'status_changed' => 'order.status_changed',
            'address_fixed' => 'order.address_fixed',
            default => 'order.updated',
        };
        $this->order($e->workspaceId, $e->orderId, $event, array_filter(['previous_status' => $e->from?->value, 'origin' => $e->origin], fn (mixed $v): bool => $v !== null));
    }

    public function deliveryChanged(OrderDeliveryChanged $e): void
    {
        $this->order($e->workspaceId, $e->orderId, 'order.delivery_changed', ['by' => $e->by]);
    }

    public function conversationAssigned(ConversationAssigned $e): void
    {
        $this->later($e->workspaceId, 'conversation.assigned', fn (): array => ['conversation' => [
            'id' => $e->conversationId, 'assignee_id' => $e->assigneeId, 'team_id' => $e->teamId,
            'previous_assignee_id' => $e->previousAssigneeId, 'previous_team_id' => $e->previousTeamId,
        ], 'source' => $e->source, 'reason' => $e->reason]);
    }

    /** A customer opened a new conversation or reopened a closed one (after commit already). */
    public function customersWrote(CustomersWrote $e): void
    {
        // asked once for the batch, not once per customer
        if (array_filter($e->conversations, fn ($c): bool => $c->opened !== null) === [] || ! $this->webhooks->wants($e->workspaceId, 'conversation.opened')) {
            return;
        }
        foreach ($e->conversations as $c) {
            if ($c->opened !== null) {
                $this->later($e->workspaceId, 'conversation.opened', fn (): array => ['conversation' => [
                    'id' => $c->conversationId, 'contact_id' => $c->contactId, 'number_id' => $c->numberId, 'status' => 'open',
                ], 'opened' => $c->opened, 'by' => 'customer', 'message_id' => $c->messageId]);
            }
        }
    }

    /** Every customer message (inside the logging transaction: set-based, the work after commit). */
    public function messagesLogged(MessagesLogged $e): void
    {
        $inbound = array_values(array_filter($e->messages, fn ($m): bool => $m->direction === Direction::Inbound));
        if ($inbound === []) {
            return;
        }
        $workspaceId = $e->workspaceId;
        $this->batch->afterwards(fn () => $this->inWorkspace($workspaceId, function () use ($workspaceId, $inbound): void {
            if (! $this->webhooks->wants($workspaceId, 'message.received')) {
                return;
            }
            $contacts = $this->contacts->idsByPhone(array_map(fn ($m): string => $m->contactPhone, $inbound));
            foreach ($inbound as $m) {
                $this->webhooks->enqueue($workspaceId, 'message.received', ['message' => [
                    'id' => $m->messageId, 'number_id' => $m->numberId, 'contact_id' => $contacts[$m->contactPhone] ?? null,
                    'from' => $m->contactPhone, 'name' => $m->contactName, 'type' => $m->type, 'text' => $m->preview,
                    'from_ad' => $m->fromAd, 'at' => $m->at->format(DATE_ATOM),
                ]]);
            }
        }));
    }

    public function integration(IntegrationEvent $e): void
    {
        $this->later($e->workspaceId, $e->type, fn (): array => $e->data);
    }

    /** @param array<string, mixed> $extra */
    private function order(string $workspaceId, string $orderId, string $event, array $extra): void
    {
        $this->later($workspaceId, $event, function () use ($orderId, $extra): ?array {
            $order = $this->orders->find($orderId);

            return $order === null ? null : ['order' => PublicOrder::present($order, true), ...$extra];
        });
    }

    /** @param \Closure(): (array<string, mixed>|null) $data built only when someone wants the event */
    private function later(string $workspaceId, string $event, \Closure $data): void
    {
        $send = function () use ($workspaceId, $event, $data): void {
            if (! $this->webhooks->wants($workspaceId, $event)) {
                return;
            }
            $payload = $data();
            if ($payload !== null) {
                $this->webhooks->enqueue($workspaceId, $event, $payload);
            }
        };
        $this->batch->afterwards(fn () => $this->inWorkspace($workspaceId, $send));
    }

    /**
     * Already inside the workspace (a request, a job: the usual case), no switch: with two shards a switch costs four
     * statements, and an event nobody subscribed to should cost at most the one cached read.
     *
     * @param  \Closure(): void  $work
     */
    private function inWorkspace(string $workspaceId, \Closure $work): void
    {
        $this->tenant->id() === $workspaceId ? $work() : $this->tenant->run($workspaceId, $work);
    }
}
