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

    /**
     * Rows kept (an estimate): $alertAt or more → alert, open until it is under $recoverBelow. Only ok or alert. An
     * unknown estimate (never analysed) changes nothing.
     */
    public static function forTotal(self $current, ?int $estimate, int $alertAt, int $recoverBelow): self
    {
        if ($estimate === null) {
            return $current;
        }
        if ($estimate >= $alertAt) {
            return self::Alert;
        }

        return $current === self::Alert && $estimate >= $recoverBelow ? self::Alert : self::Ok;
    }
}
