<?php

declare(strict_types=1);

namespace Modules\Campaigns\Domain;

/**
 * A campaign's life: draft → scheduled → sending → completed, or cancelled (before it ends) or failed (refused when it
 * was due to start: the daily cap, a template no longer approved, a disconnected number, no audience left).
 * `scheduled → scheduled` is a start moved out of quiet hours.
 */
enum CampaignStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Sending = 'sending';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    public function canMoveTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Draft => [self::Scheduled, self::Cancelled],
            self::Scheduled => [self::Scheduled, self::Sending, self::Cancelled, self::Failed],
            self::Sending => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled, self::Failed => [],
        }, true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled, self::Failed], true);
    }
}
