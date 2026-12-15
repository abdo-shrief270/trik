<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Campaigns\Domain\QuietHours;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * When a campaign may start (#126): marketing never goes out in quiet hours (config `campaigns.quiet_hours`, default
 * 22:00-09:00) in the workspace's time zone (its settings, #92, default Africa/Cairo; `campaigns.timezone` only
 * outside a workspace), and a send that would run into them starts when they end. Utility templates (order updates)
 * are not held back.
 */
final class CampaignClock
{
    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceLocale $locale) {}

    public function quietHours(): QuietHours
    {
        return QuietHours::parse((string) config('campaigns.quiet_hours', '22:00-09:00'), $this->timezone());
    }

    /** The active workspace's time zone; the config's (CAMPAIGNS_TIMEZONE) when there is no workspace. */
    private function timezone(): string
    {
        $workspaceId = $this->tenant->id();

        return $workspaceId !== null ? $this->locale->timezone($workspaceId) : (string) config('campaigns.timezone', 'Africa/Cairo');
    }

    /** How long sending `$count` messages takes at the number's rate (WhatsApp's default 80 a second). */
    public function estimatedSeconds(int $count): int
    {
        return (int) ceil($count / max(1, (int) config('whatsapp.default_messages_per_second', 80)));
    }

    /**
     * When the next part of a campaign sent in parts may go out: the workspace's next midnight (the daily broadcast
     * limit starts again then), moved to the end of quiet hours for marketing (`$count` messages must fit before they
     * come back). `$after` defaults to now.
     */
    public function nextDayStart(ConsentPurpose $purpose, int $count, string $workspaceId, ?CarbonImmutable $after = null): CarbonImmutable
    {
        // the day added before its start is taken: right after clocks go forward at midnight, the next day starts at 00:00
        $midnight = ($after ?? CarbonImmutable::now())->setTimezone($this->locale->timezone($workspaceId))->addDay()->startOfDay();
        if ($purpose !== ConsentPurpose::Marketing) {
            return $midnight->utc();
        }

        return CarbonImmutable::instance($this->quietHours()->nextAllowed($midnight->toDateTimeImmutable(), $this->estimatedSeconds($count)))->utc();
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
