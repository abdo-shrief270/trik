<?php

declare(strict_types=1);

namespace Modules\Orders\Application\Events;

use App\Support\Events\OutboxEvent;
use Illuminate\Support\Str;

/** packages/contracts/events/order.confirmed.v1: written to the outbox with the change (#29), then published in process. */
final readonly class OrderConfirmed implements OutboxEvent
{
    public string $eventId;

    public string $occurredAt;

    /** @param 'whatsapp'|'call'|'sms'|'agent' $channel */
    public function __construct(
        public string $workspaceId,
        public string $orderId,
        public string $channel,
        public ?string $confirmedBy = null,
    ) {
        $this->eventId = (string) Str::uuid7();
        $this->occurredAt = now()->utc()->format('Y-m-d\TH:i:s.vP');
    }

    public function aggregateId(): string
    {
        return $this->orderId;
    }

    /** @return array{event_id: string, schema: string, occurred_at: string, workspace_id: string, data: array<string, mixed>} the contract payload */
    public function toContract(): array
    {
        return [
            'event_id' => $this->eventId,
            'schema' => 'order.confirmed.v1',
            'occurred_at' => $this->occurredAt,
            'workspace_id' => $this->workspaceId,
            'data' => ['order_id' => $this->orderId, 'channel' => $this->channel, 'confirmed_by' => $this->confirmedBy],
        ];
    }
}
