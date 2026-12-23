<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Support\Events\IntegrationEvent;
use App\Support\Tenancy\TenantContext;
use Modules\Campaigns\Application\CampaignDirectory;
use Modules\Inbox\Application\Events\ConversationAssigned;
use Modules\Inbox\Application\Events\MentionsCreated;
use Modules\Notifications\Domain\NotificationEvent;
use Modules\Orders\Application\Events\OrderDeliveryChanged;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Domain\DeliveryStatus;

/**
 * Where notifications come from (W64):
 *  - mentioned: Inbox's MentionsCreated, inside the note's transaction (a set-based insert, documented in the README);
 *  - assigned: Inbox's ConversationAssigned to a new assignee (a person or the automatic assignment), in its transaction;
 *  - delivery_failed: Orders' OrderDeliveryChanged to a failed attempt, to the order's owner (after commit);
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
        if ($e->status !== DeliveryStatus::FailedAttempt) {
            return;
        }
        $this->safely($e->workspaceId, function () use ($e): int {
            $owner = app(OrderReader::class)->find($e->orderId)?->ownerId;

            return $owner === null ? 0 : $this->notifier->notify(NotificationEvent::DELIVERY_FAILED, [$owner], ['order', $e->orderId], null, ['status' => $e->status->value]);
        });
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
