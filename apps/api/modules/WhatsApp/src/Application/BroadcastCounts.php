<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Carbon\CarbonImmutable;

/**
 * A broadcast's sends per status now (#354). `sent`, `delivered` and `read` are where each send is now, so a read
 * message counts in `read` only: the funnel (reached at least) is in toApi().
 */
final readonly class BroadcastCounts
{
    public function __construct(
        public string $broadcastId,
        public int $queued,
        public int $sent,
        public int $delivered,
        public int $read,
        public int $failed,
        public int $cancelled,
        public CarbonImmutable $updatedAt,
    ) {}

    public function total(): int
    {
        return $this->queued + $this->sent + $this->delivered + $this->read + $this->failed + $this->cancelled;
    }

    /** @return array{total: int, queued: int, sent: int, delivered: int, read: int, failed: int, cancelled: int, reached: array{sent: int, delivered: int, read: int}, updated_at: string} */
    public function toApi(): array
    {
        return [
            'total' => $this->total(),
            'queued' => $this->queued,
            'sent' => $this->sent,
            'delivered' => $this->delivered,
            'read' => $this->read,
            'failed' => $this->failed,
            'cancelled' => $this->cancelled,
            // accepted by WhatsApp / delivered / read at least once: what a campaign report shows
            'reached' => [
                'sent' => $this->sent + $this->delivered + $this->read,
                'delivered' => $this->delivered + $this->read,
                'read' => $this->read,
            ],
            'updated_at' => $this->updatedAt->toIso8601String(),
        ];
    }
}
