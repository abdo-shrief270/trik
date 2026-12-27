<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Modules\WhatsApp\Application\Dispatcher\NumberPace;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\MessagingTier;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use RuntimeException;

/**
 * The dispatcher's per-number rules (#330), shared by the broadcast drain and single sends:
 *  - **throughput:** a number sends at most its messages per second: Meta's standard 80 (`WHATSAPP_DEFAULT_MPS`), or
 *    1,000 once Meta raised the number to high throughput (stored by the health check). It has one clock for everybody who
 *    sends from it, and each message its own moment on it, 95% of that rate (NumberPace::PERCENT): moments();
 *  - **cool-down:** when the provider throttles (HTTP 429, Meta 4 / 80007 / 130429 / 131056), the whole number pauses
 *    for the provider's Retry-After (else a backoff), so parallel drains and sends stop hammering it at once;
 *  - **retries:** a 5xx or timeout retries that message with backoff (the callers' own schedules; a campaign only
 *    when WhatsApp certainly didn't take it); a permanent error fails it at once.
 * Clock and cool-down are cache keys (shared by every worker). A number that was handed to the Go dispatcher (ADR 0017) has both in
 * the database instead (NumberPace), shared by both. Stateless (Octane).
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

    /** As coolingFor(), but only what PHP's own throttles say: for a caller that asks for moments() next. */
    public static function throttledFor(string $numberId): int
    {
        $until = Cache::get(self::key($numberId));

        return is_numeric($until) ? max(0, (int) $until - now()->getTimestamp()) : 0;
    }

    /**
     * Takes the number's next $count moments: seconds until the first (`wait`) and from one to the next (`gap`), or how long the number is
     * paused (`cooling`; nothing taken). A first moment more than $within seconds away isn't taken: others keep the number busy.
     *
     * @return array{wait: float, gap: float, cooling: int}
     */
    public static function moments(WhatsAppNumber $number, int $count = 1, float $within = 3600.0): array
    {
        $gap = 1 / NumberPace::perSecond($number);

        return NumberPace::take($number->id, $count, $within) ?? ['wait' => self::tick($number->id, $count * $gap, $within), 'gap' => $gap, 'cooling' => 0];
    }

    /**
     * Before one message goes to the provider: takes the number's next moment and sleeps until then (a fraction of a second).
     * Returns the seconds to wait instead when it is paused.
     */
    public static function turn(WhatsAppNumber $number): int
    {
        if ($number->provider === Provider::Lab) {
            return 0; // never calls WhatsApp, and the Lab's load runs measure Trik
        }
        $moment = self::moments($number);
        if ($moment['cooling'] === 0 && $moment['wait'] > 0) {
            Sleep::for((int) ceil($moment['wait'] * 1_000_000))->microseconds();
        }

        return $moment['cooling'];
    }

    /** The clock in Redis moves on by $seconds; returns how long it is until where it stood, more than $within when it didn't move. */
    private static function tick(string $numberId, float $seconds, float $within): float
    {
        $store = Cache::getStore();
        $key = 'whatsapp-clock:'.$numberId;
        if (! $store instanceof RedisStore) { // tests: one process
            $now = microtime(true);
            $next = max($now, (float) Cache::get($key, 0.0));
            if ($next - $now <= $within) {
                Cache::put($key, $next + $seconds, 60);
            }

            return $next - $now;
        }
        // microseconds by Redis's own clock, the same for every worker
        $wait = $store->connection()->command('eval', [<<<'LUA'
            local time = redis.call('time')
            local now = time[1] * 1000000 + time[2]
            local next = math.max(now, tonumber(redis.call('get', KEYS[1]) or 0))
            if next - now <= tonumber(ARGV[2]) then
                redis.call('set', KEYS[1], string.format('%.0f', next + ARGV[1]), 'px', math.ceil((next + ARGV[1] - now) / 1000) + 1000)
            end
            return next - now
            LUA, [$store->getPrefix().$key, (int) round($seconds * 1e6), (int) ($within * 1e6)], 1]);
        if (! is_numeric($wait)) {
            throw new RuntimeException('The number\'s clock could not be read in Redis.');
        }

        return (int) $wait / 1e6;
    }

    /** Seconds to wait after a throttle: what the provider says, else a backoff. */
    public static function pauseAfter(ProviderRequestFailed $e, int $attempt = 1): int
    {
        return $e->retryAfter ?? self::THROTTLE_BACKOFF[min(max(0, $attempt - 1), count(self::THROTTLE_BACKOFF) - 1)];
    }

    /** Pauses the number after a throttle; returns the seconds to wait. */
    public static function throttled(string $numberId, ProviderRequestFailed $e, int $attempt = 1): int
    {
        $wait = self::pauseAfter($e, $attempt);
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
