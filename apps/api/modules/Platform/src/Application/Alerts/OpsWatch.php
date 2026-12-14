<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use Illuminate\Support\Facades\Log;
use Modules\Platform\Application\AlertChannels;
use Modules\Platform\Application\PlatformAlerts;
use Modules\Platform\Domain\AlertLevel;
use Throwable;

/**
 * One run of `platform:watch` (every minute, from the scheduler, never the queue): each source read, each of its keys
 * checked (PlatformAlerts::check(): state, hold, notices), then the alert URL pinged as "all good" only when no key of
 * any source is in alert.
 *
 * A source that throws while reading is unknown for this run, every key of it: no state moves, nothing is sent, an
 * open alert stays open (and keeps the ping away). It is logged once, when it stops being readable, not every minute.
 * A failure to store a state is not caught: the run fails, the scheduler records it and the ping is missed.
 */
final class OpsWatch
{
    public function __construct(
        private readonly PlatformAlerts $alerts,
        private readonly AlertChannels $channels,
        private readonly AlertSources $sources,
    ) {}

    /**
     * @return array{levels: array<string, AlertLevel|null>, readings: array<string, array<string, mixed>>} per key: the
     *                                                                                                      level after this run (null: unknown) and the reading
     */
    public function run(): array
    {
        $levels = [];
        $readings = [];
        $open = false;
        foreach ($this->sources->all() as $source) {
            $keys = $source->keys();
            if ($keys === []) {
                continue;
            }
            try {
                $read = $source->read();
            } catch (Throwable $e) {
                $open = $this->unreadable($source, $keys, $e) || $open;
                foreach ($keys as $key) {
                    $levels[$key] = null;
                }

                continue;
            }
            $missing = array_values(array_diff($keys, array_keys($read)));
            if ($missing !== []) {
                $open = $this->unreadable($source, $missing, new SourceUnreadable('no reading')) || $open;
            }
            foreach ($keys as $key) {
                if (! isset($read[$key])) {
                    $levels[$key] = null;

                    continue;
                }
                $reading = $read[$key];
                $levels[$key] = $this->alerts->check(
                    $key,
                    fn (AlertLevel $now): AlertLevel => $source->rule($key, $now, $reading),
                    $reading,
                    $source->remindSeconds($key),
                    $source->holdSeconds($key),
                    fn (): ?string => $source->latestError($key),
                );
                $readings[$key] = $reading;
                $open = $open || $levels[$key] === AlertLevel::Alert;
            }
        }

        if (! $open) {
            $this->channels->healthy($this->body($levels, $readings));
        }

        return ['levels' => $levels, 'readings' => $readings];
    }

    /**
     * Marks the keys unknown; logs once when one of them was readable on the run before.
     *
     * @param  list<string>  $keys
     * @return bool one of them is still an open alert
     */
    private function unreadable(AlertSource $source, array $keys, Throwable $e): bool
    {
        $open = false;
        $fresh = false;
        foreach ($keys as $key) {
            $was = $this->alerts->unknown($key, $e);
            $open = $open || $was['state'] === AlertLevel::Alert;
            $fresh = $fresh || $was['fresh'];
        }
        if ($fresh) {
            // the class and our own reason only: a driver's message can hold a host or a URL
            Log::warning('platform:watch could not read a source', [
                'source' => $source->family(), 'keys' => $keys, 'error' => $e::class,
                'reason' => $e instanceof SourceUnreadable ? $e->getMessage() : null,
            ]);
        }

        return $open;
    }

    /**
     * The "all good" ping's body: the failed-jobs reading as #500 sent it, and every key's level.
     *
     * @param  array<string, AlertLevel|null>  $levels
     * @param  array<string, array<string, mixed>>  $readings
     * @return array<string, mixed>
     */
    private function body(array $levels, array $readings): array
    {
        $body = [];
        if (isset($readings[PlatformAlerts::RATE])) {
            $body = [
                'state' => $levels[PlatformAlerts::RATE]?->value, 'total_state' => ($levels[PlatformAlerts::TOTAL] ?? null)?->value,
                ...$readings[PlatformAlerts::RATE],
            ];
        }

        return [...$body, 'alerts' => array_map(fn (?AlertLevel $l): string => $l->value ?? 'unknown', $levels)];
    }
}
