<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use DateTimeZone;
use Modules\Team\Domain\BusinessCalendar;
use Modules\Team\Domain\Closures;
use Modules\Team\Domain\WeeklyHours;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Is the workspace open (#59)? Business hours per weekday and closures, in the workspace's time zone. Used by the
 * automatic assignment (agents on shift), away messages and response targets. Active workspace only.
 */
final class WorkingHours
{
    public function __construct(private readonly TenantContext $tenant, private readonly WorkspaceLocale $locale) {}

    public function calendar(?TeamSettings $settings = null): BusinessCalendar
    {
        $settings ??= TeamSettings::current();
        $zone = $this->zone();

        return $settings->hours_enabled
            ? new BusinessCalendar($settings->weeklyHours(), $settings->closureDays(), $zone)
            : BusinessCalendar::alwaysOpen($zone);
    }

    public function isOpen(?DateTimeInterface $at = null, ?TeamSettings $settings = null): bool
    {
        return $this->calendar($settings)->isOpen($at ?? now());
    }

    /**
     * An agent's own shift (null: the workspace's hours). The workspace's closures apply to shifts too.
     *
     * @param  array<string, mixed>|null  $shift
     */
    public function agentCalendar(?array $shift, ?TeamSettings $settings = null): BusinessCalendar
    {
        $settings ??= TeamSettings::current();
        if ($shift === null) {
            return $this->calendar($settings);
        }

        return new BusinessCalendar(WeeklyHours::fromArray($shift), $settings->hours_enabled ? $settings->closureDays() : Closures::fromArray([]), $this->zone());
    }

    public function zone(): DateTimeZone
    {
        return new DateTimeZone($this->locale->timezone($this->tenant->require()));
    }
}
