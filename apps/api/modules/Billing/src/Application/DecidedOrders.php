<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

/**
 * The orders whose overage decision this request or job has just written (AccessCache::confirmationBlocked), so the
 * listener that runs right after the confirmation engine's, in the same synchronous dispatch, doesn't send an
 * `update … where gate is null` that can't match (follow-up 2026-12-22: one wasted statement per new COD order).
 * Scoped (reset per request under Octane and per job in a worker); a hint only: an order missing here is still marked
 * correctly by the statement itself. Bounded, so a long-lived scope never grows.
 */
final class DecidedOrders
{
    private const int MAX = 256;

    /** @var array<string, true> */
    private array $ids = [];

    public function add(string $orderId): void
    {
        unset($this->ids[$orderId]);
        $this->ids[$orderId] = true;
        if (count($this->ids) > self::MAX) {
            unset($this->ids[array_key_first($this->ids)]);
        }
    }

    /** Was $orderId decided in this scope? Forgets it (each order is asked about once). */
    public function pull(string $orderId): bool
    {
        if (! isset($this->ids[$orderId])) {
            return false;
        }
        unset($this->ids[$orderId]);

        return true;
    }
}
