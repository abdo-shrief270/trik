<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Events;

use App\Support\Events\OutboxEvent;
use Illuminate\Support\Str;

/**
 * packages/contracts/events/deposit.paid.v1: a gateway said a deposit link was paid (#29). Written to the outbox with
 * the change, published in process after commit. Only the gateways the contract lists (GATEWAYS); manual transfers
 * an agent marks received are not this event.
 */
final readonly class DepositPaid implements OutboxEvent
{
    /** The gateways deposit.paid.v1 knows. */
    public const array GATEWAYS = ['paymob', 'kashier', 'fawry'];

    public string $eventId;

    public string $occurredAt;

    public function __construct(
        public string $workspaceId,
        public string $orderId,
        public string $depositId,
        public string $gateway,
        public int $amountMinor,
        public string $currency,
        public ?string $reference = null,
    ) {
        $this->eventId = (string) Str::uuid7();
        $this->occurredAt = now()->utc()->format('Y-m-d\TH:i:s.vP');
    }

    public static function inContract(string $gateway): bool
    {
        return in_array($gateway, self::GATEWAYS, true);
    }

    public function aggregateId(): string
    {
        return $this->orderId;
    }

    public function toContract(): array
    {
        return [
            'event_id' => $this->eventId,
            'schema' => 'deposit.paid.v1',
            'occurred_at' => $this->occurredAt,
            'workspace_id' => $this->workspaceId,
            'data' => array_filter([
                'order_id' => $this->orderId,
                'gateway' => $this->gateway,
                'amount_minor' => $this->amountMinor,
                'currency' => $this->currency,
                'gateway_reference' => $this->reference,
            ], fn (mixed $v): bool => $v !== null),
        ];
    }
}
