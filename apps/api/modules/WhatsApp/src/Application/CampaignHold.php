<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Cache\WindowCounter;
use Illuminate\Support\Facades\Cache;

/**
 * Holds a number's campaigns while WhatsApp is failing. A campaign message without a clear answer is given up, so a
 * campaign that went on through an outage would lose every customer it asks for. As the Go dispatcher does it
 * (services/internal/dispatch, `watch`): eight failures in a row hold the number for 2 seconds; after that each message
 * is a probe, and one that fails holds it for twice as long, a minute at most. A clear answer ends it. Throttles are
 * neither (SendRate pauses the number for those), and single messages don't wait for it. In the cache, shared by the
 * workers. Stateless (Octane).
 */
final class CampaignHold
{
    private const int IN_A_ROW = 8;

    private const int LONGEST_SECONDS = 60;

    private const int FORGET_SECONDS = 3600;

    /** Seconds the number's campaigns still have to wait (0: send). */
    public static function secondsFor(string $numberId): int
    {
        $until = Cache::get(self::key('until', $numberId));

        return is_numeric($until) ? max(0, (int) $until - now()->getTimestamp()) : 0;
    }

    /** Failures in a row. IN_A_ROW and more: the number was held, and no message has had a clear answer since. */
    public static function failures(string $numberId): int
    {
        $failures = Cache::get(self::key('failures', $numberId));

        return is_numeric($failures) ? (int) $failures : 0;
    }

    /** How many calls may be open while $failures came in a row: none more than it takes to hold the number, then one, the probe. */
    public static function callsAfter(int $failures): int
    {
        return $failures === 0 ? PHP_INT_MAX : max(1, self::IN_A_ROW - $failures);
    }

    /** WhatsApp couldn't be reached, failed, or gave no clear answer. */
    public static function failed(string $numberId): void
    {
        if (self::secondsFor($numberId) > 0) {
            return; // it was asked before the hold began: once is enough
        }
        $trip = WindowCounter::add(Cache::store(), self::key('failures', $numberId), 1, self::FORGET_SECONDS) - self::IN_A_ROW + 1;
        if ($trip > 0) {
            $seconds = min(self::LONGEST_SECONDS, 2 ** min($trip, 6));
            Cache::put(self::key('until', $numberId), now()->getTimestamp() + $seconds, $seconds + 5);
        }
    }

    /** WhatsApp took a message or refused it: it works. */
    public static function answered(string $numberId): void
    {
        Cache::forget(self::key('failures', $numberId));
    }

    private static function key(string $what, string $numberId): string
    {
        return "whatsapp-campaign-hold:{$what}:{$numberId}";
    }
}
