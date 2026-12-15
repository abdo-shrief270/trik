<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Facades\Cache;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\MessagingTier;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * The dispatcher's per-number rules (#330), shared by the broadcast drain and single sends:
 *  - **throughput:** a number sends at most its messages per second: Meta's standard 80 (`WHATSAPP_DEFAULT_MPS`), or
 *    1,000 once Meta raised the number to high throughput (stored by the health check);
 *  - **cool-down:** when the provider throttles (HTTP 429, Meta 4 / 80007 / 130429 / 131056), the whole number pauses
 *    for the provider's Retry-After (else a backoff), so parallel drains and sends stop hammering it at once;
 *  - **retries:** a 5xx or timeout retries that message with backoff (the callers' own schedules); a permanent error
 *    fails it at once.
 * The cool-down is a cache key with a deadline (shared by every worker). Stateless (Octane).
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
        $until = Cache::get(self::key($numberId));

        return is_numeric($until) ? max(0, (int) $until - now()->getTimestamp()) : 0;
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

        return $wait;
    }

    private static function key(string $numberId): string
    {
        return 'whatsapp-cooldown:'.$numberId;
    }
}
