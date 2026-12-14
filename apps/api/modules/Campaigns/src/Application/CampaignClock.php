<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Carbon\CarbonImmutable;
use Modules\Campaigns\Domain\QuietHours;
use Modules\Contacts\Domain\ConsentPurpose;

/**
 * When a campaign may start (#126): marketing never goes out in quiet hours (config `campaigns.quiet_hours`, default
 * 22:00-09:00, in `campaigns.timezone`, default Africa/Cairo: workspaces have no time zone of their own yet), and a send
 * that would run into them starts when they end. Utility templates (order updates) are not held back.
 */
final class CampaignClock
{
    public function quietHours(): QuietHours
    {
        return QuietHours::parse((string) config('campaigns.quiet_hours', '22:00-09:00'), (string) config('campaigns.timezone', 'Africa/Cairo'));
    }

    /** How long sending `$count` messages takes at the number's rate (WhatsApp's default 80 a second). */
    public function estimatedSeconds(int $count): int
    {
        return (int) ceil($count / max(1, (int) config('whatsapp.default_messages_per_second', 80)));
    }

    /**
     * The start for a campaign asked to start at `$requested` (null: now).
     *
     * @return array{at: CarbonImmutable, deferred: bool}
     */
    public function startAt(ConsentPurpose $purpose, int $count, ?CarbonImmutable $requested = null): array
    {
        $now = CarbonImmutable::now();
        $at = $requested === null || $requested->lessThan($now) ? $now : $requested;

        if ($purpose !== ConsentPurpose::Marketing) {
            return ['at' => $at->utc(), 'deferred' => false];
        }

        $allowed = CarbonImmutable::instance($this->quietHours()->nextAllowed($at->toDateTimeImmutable(), $this->estimatedSeconds($count)))->utc();

        return ['at' => $allowed, 'deferred' => $allowed->greaterThan($at)];
    }
}
