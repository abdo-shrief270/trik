<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Modules\WhatsApp\Application\Dispatcher\NumberPace;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\MessagingTier;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * The dispatcher's per-number rules (#330), shared by the broadcast drain and single sends:
 *  - **throughput:** a number sends at most its messages per second: Meta's standard 80 (`WHATSAPP_DEFAULT_MPS`), or
 *    1,000 once Meta raised the number to high throughput (stored by the health check);
 *  - **cool-down:** when the provider throttles (HTTP 429, Meta 4 / 80007 / 130429 / 131056), the whole number pauses
 *    for the provider's Retry-After (else a backoff), so parallel drains and sends stop hammering it at once;
 *  - **retries:** a 5xx or timeout retries that message with backoff (the callers' own schedules; a campaign only
 *    when WhatsApp certainly didn't take it); a permanent error fails it at once.
 * The cool-down is a cache key with a deadline (shared by every worker). A number that was handed to the Go dispatcher
 * (ADR 0017) has its clock and its cool-down in the database as well (NumberPace), shared by both. Stateless (Octane).
 */
final class SendRate
{
    /** Backoff when the provider throttles without saying how long (seconds, by attempt). */
    public const array THROTTLE_BACKOFF = [2, 5, 15, 30, 60];

    public static function messagesPerSecond(WhatsAppNumber $number): int
    {
        return MessagingTier::messagesPerSecond($number->throughput_level, max(1, (int) config('whatsapp.default_messages_per_second', MessagingTier::STANDARD_MPS)));
    }

    /** Seconds the number still has to wait after a throttle (0: send). */
    public static function coolingFor(string $numberId): int
    {
        return max(self::throttledFor($numberId), NumberPace::pausedFor($numberId));
    }

    /** As coolingFor(), but only what PHP's own throttles say: for a caller that asks NumberPace::take() next. */
    public static function throttledFor(string $numberId): int
    {
        $until = Cache::get(self::key($numberId));

        return is_numeric($until) ? max(0, (int) $until - now()->getTimestamp()) : 0;
    }

    /**
     * Before one message goes to the provider: on a number the Go dispatcher sends from too, takes the number's next
     * moment and sleeps until then (a fraction of a second). Returns the seconds to wait instead when it is paused.
     */
    public static function turn(string $numberId): int
    {
        $moment = NumberPace::take($numberId);
        if (($moment['cooling'] ?? 0) > 0) {
            return $moment['cooling'];
        }
        self::sleepUntil($moment);

        return 0;
    }

    /** @param array{wait: float, cooling: int}|null $moment NumberPace::take() */
    public static function sleepUntil(?array $moment): void
    {
        if ($moment !== null && $moment['wait'] > 0) {
            Sleep::for((int) ceil($moment['wait'] * 1_000_000))->microseconds();
        }
    }

    /** Pauses the number after a throttle; returns the seconds to wait. */
    public static function throttled(string $numberId, ProviderRequestFailed $e, int $attempt = 1): int
    {
        $wait = $e->retryAfter ?? self::THROTTLE_BACKOFF[min(max(0, $attempt - 1), count(self::THROTTLE_BACKOFF) - 1)];
        $until = now()->getTimestamp() + $wait;
        // never shorten a longer pause another worker set
        if ($until > (int) Cache::get(self::key($numberId), 0)) {
            Cache::put(self::key($numberId), $until, $wait + 5);
        }
        NumberPace::pause($numberId, $wait);

        return $wait;
    }

    private static function key(string $numberId): string
    {
        return 'whatsapp-cooldown:'.$numberId;
    }
}
