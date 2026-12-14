<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

/**
 * An operational signal's level (platform_alerts.state), with hysteresis so a count hovering at the threshold doesn't
 * open and close the alert every minute. `warn` is shown in Trik HQ and never notifies anyone.
 */
enum AlertLevel: string
{
    case Ok = 'ok';
    case Warn = 'warn';
    case Alert = 'alert';

    /**
     * Failures in the window: none → ok, some → warn, $alertAt or more → alert. An open alert stays open down to
     * $stayAt, then falls to warn (or ok at none).
     */
    public static function forRate(self $current, int $count, int $alertAt, int $stayAt): self
    {
        if ($count >= $alertAt || ($current === self::Alert && $count >= $stayAt)) {
            return self::Alert;
        }

        return $count > 0 ? self::Warn : self::Ok;
    }

    /** Rows kept (an estimate): $alertAt or more → alert, open until it is under $recoverBelow. Only ok or alert. */
    public static function forTotal(self $current, int $estimate, int $alertAt, int $recoverBelow): self
    {
        if ($estimate >= $alertAt) {
            return self::Alert;
        }

        return $current === self::Alert && $estimate >= $recoverBelow ? self::Alert : self::Ok;
    }

    /**
     * A measure with a warn line, an alert line and a lower recovery line: $alertAt or more → alert; an open alert
     * stays open down to $recoverBelow; otherwise $warnAt or more → warn (a null $warnAt never warns), else ok. A null
     * $alertAt never alerts (a warn-only signal).
     */
    public static function forValue(self $current, int|float $value, int|float|null $warnAt, int|float|null $alertAt, int|float|null $recoverBelow = null): self
    {
        if ($alertAt !== null && ($value >= $alertAt || ($current === self::Alert && $value >= ($recoverBelow ?? $alertAt)))) {
            return self::Alert;
        }

        return $warnAt !== null && $value >= $warnAt ? self::Warn : self::Ok;
    }

    /** The loudest of several levels (ok when none). */
    public static function loudest(self ...$levels): self
    {
        $loudest = self::Ok;
        foreach ($levels as $level) {
            if ($level->rank() > $loudest->rank()) {
                $loudest = $level;
            }
        }

        return $loudest;
    }

    public function rank(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Warn => 1,
            self::Alert => 2,
        };
    }
}
