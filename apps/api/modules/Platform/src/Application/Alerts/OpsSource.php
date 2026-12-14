<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use Illuminate\Database\Connection;

/**
 * What the ops sources share: the hold and reminder from `trik.alerts.hold_minutes` / `reminder_minutes` (60 each), no
 * extra line for the email, and a bounded database read.
 */
abstract class OpsSource implements AlertSource
{
    public function holdSeconds(string $key): int
    {
        return max(0, (int) config('trik.alerts.hold_minutes', 60)) * 60;
    }

    public function remindSeconds(string $key): int
    {
        return max(1, (int) config('trik.alerts.reminder_minutes', 60)) * 60;
    }

    public function latestError(string $key): ?string
    {
        return null;
    }

    /**
     * Runs $read with a statement timeout (`trik.alerts.statement_timeout_ms`): a read that would hold up the watch fails
     * instead, and the source is unknown for this run.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    protected static function bounded(Connection $db, callable $read): mixed
    {
        return $db->transaction(function () use ($db, $read): mixed {
            $db->statement('set local statement_timeout = '.max(100, (int) config('trik.alerts.statement_timeout_ms', 5000)));

            return $read();
        });
    }

    /** A configured number, or the default when unset. */
    protected static function number(string $key, int|float $default): int|float
    {
        $v = config("trik.alerts.{$key}");

        return is_int($v) || is_float($v) ? $v : $default;
    }
}
