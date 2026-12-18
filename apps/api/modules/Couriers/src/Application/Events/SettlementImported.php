<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Events;

/**
 * A courier's settlement was imported (#202): the matched orders now carry the courier's fees. Published after commit.
 * The Profit module recomputes those orders' days (#220).
 */
final readonly class SettlementImported
{
    /** @param list<string> $orderIds the orders whose shipments the settlement matched */
    public function __construct(
        public string $workspaceId,
        public string $settlementId,
        public array $orderIds,
    ) {}
}
