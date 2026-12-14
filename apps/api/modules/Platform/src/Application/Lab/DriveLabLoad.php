<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use App\Support\Cache\Durable;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\Platform\Infrastructure\Models\LabLoad;
use Modules\WhatsApp\Application\LabNumbers;

/**
 * Drives a load run (#439) in slices of about 20 s, each dispatching the next, so no job outlives the queue's retry
 * window and a stop takes effect within a second.
 *
 *  1. sending:  each second, `rate` deliveries at once (at most `concurrency` in flight), with each one's latency;
 *     a point per second: sent, accepted, rejected, p50/p95/p99, the lab number's backlog and the real backlog.
 *     It stops early on a manual stop, more than 1% rejected over 10 s, or a real (non-lab) backlog over 500.
 *  2. draining: the backlog sampled each second until it's empty (or `drain_seconds`), for the drain throughput.
 *
 * If the driver can't send a second's deliveries within that second, it says so ("behind"): the rate measured is
 * what was achieved, never what was asked.
 */
final class DriveLabLoad implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    private const int SLICE_SECONDS = 20;

    /** Latency histogram bounds (ms): percentiles over the whole run without keeping every sample. */
    public const array BUCKETS = [1, 2, 3, 5, 7, 10, 15, 20, 30, 50, 75, 100, 150, 200, 300, 500, 750, 1000, 2000, 5000, 10000];

    public function __construct(public readonly string $loadId)
    {
        $this->onQueue((string) config('trik.lab.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return $this->loadId;
    }

    public static function stopKey(string $loadId): string
    {
        return "lab:load:{$loadId}:stop";
    }

    public function handle(LabTransport $transport, LabNumbers $numbers, TenantContext $tenant): void
    {
        $load = LabLoad::query()->find($this->loadId);
        $env = $load === null ? null : LabEnvironment::query()->find($load->environment_id);
        if ($load === null || $env === null || ! in_array($load->status, LabLoad::ACTIVE, true)) {
            return;
        }
        if ($load->status === 'queued') {
            $load->forceFill(['status' => 'sending', 'started_at' => now(), 'state' => ['second' => 0, 'hist' => array_fill(0, count(self::BUCKETS) + 1, 0), 'sent' => 0, 'ok' => 0, 'rejected' => 0, 'behind' => 0]])->save();
        }

        $sliceStart = microtime(true);
        $state = $load->state;
        $series = $load->series;
        $params = $load->params;
        $numberId = $env->secrets['number_id'];
        $since = Carbon::parse($load->started_at ?? now())->subSecond();

        while (microtime(true) - $sliceStart < self::SLICE_SECONDS) {
            $tick = microtime(true);

            if ($load->status === 'sending') {
                $second = (int) $state['second'];
                $requests = LoadPayloads::second($env, $params['rate'], $params['mix'], $second);
                $results = $transport->sendMany($requests, min($params['rate'], (int) config('trik.lab.load.concurrency', 64)));
                $point = self::point($results, $state, $second);
                $point['backlog'] = $tenant->run($env->workspace_id, fn (): int => $numbers->deliveryStats($numberId, $since)['pending']);
                $point['real_backlog'] = LabNumbers::realBacklog();
                $point['behind'] = microtime(true) - $tick > max(1.0, (float) config('trik.lab.load.tick_seconds', 1.0)) ? 1 : 0;
                $state['behind'] += $point['behind'];
                $series[] = $point;
                $state['second'] = $second + 1;

                $reason = $this->stopReason($load->id, $series, $point);
                if ($reason !== null || $state['second'] >= $params['seconds']) {
                    $load->status = 'draining';
                    $load->stop_reason = $reason;
                    $state['sending_ended_at'] = now()->toIso8601String();
                    $state['backlog_at_end'] = $point['backlog'];
                }
            } else { // draining
                $stats = $tenant->run($env->workspace_id, fn (): array => $numbers->deliveryStats($numberId, $since));
                $series[] = ['t' => count($series), 'phase' => 'drain', 'backlog' => $stats['pending']];
                $drained = $stats['pending'] === 0;
                $waited = now()->diffInSeconds(Carbon::parse((string) $state['sending_ended_at']), true);
                if ($drained || $waited >= (int) config('trik.lab.load.drain_seconds', 300)) {
                    $load->forceFill([
                        'status' => $load->stop_reason !== null ? 'stopped' : ($drained ? 'done' : 'failed'),
                        'stop_reason' => $load->stop_reason ?? ($drained ? null : "The backlog was not empty {$waited} s after sending ended."),
                        'state' => $state, 'series' => $series, 'finished_at' => now(),
                        'summary' => self::summary($state, $series, $stats, $params),
                    ])->save();

                    return;
                }
            }

            $load->forceFill(['state' => $state, 'series' => $series])->save();
            $rest = (float) config('trik.lab.load.tick_seconds', 1.0) - (microtime(true) - $tick);
            if ($rest > 0) {
                usleep((int) ($rest * 1_000_000));
            }
        }

        self::dispatch($load->id);
    }

    /**
     * @param  list<array{status: int, ms: float}>  $results
     * @param  array<string, mixed>  $state
     * @return array<string, int|float|string|null>
     */
    private static function point(array $results, array &$state, int $second): array
    {
        $ms = array_column($results, 'ms');
        sort($ms);
        $ok = count(array_filter($results, fn (array $r): bool => $r['status'] >= 200 && $r['status'] < 300));
        foreach ($ms as $v) {
            $state['hist'][self::bucket($v)]++;
        }
        $state['sent'] += count($results);
        $state['ok'] += $ok;
        $state['rejected'] += count($results) - $ok;

        return [
            't' => $second, 'phase' => 'send', 'sent' => count($results), 'ok' => $ok, 'rejected' => count($results) - $ok,
            'p50' => self::pct($ms, 0.50), 'p95' => self::pct($ms, 0.95), 'p99' => self::pct($ms, 0.99),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $series
     * @param  array<string, mixed>  $point
     */
    private function stopReason(string $loadId, array $series, array $point): ?string
    {
        if (Durable::store()->pull(self::stopKey($loadId)) !== null) {
            return 'Stopped by staff.';
        }
        $recent = array_slice(array_filter($series, fn (array $p): bool => ($p['phase'] ?? '') === 'send'), -10);
        $sent = array_sum(array_column($recent, 'sent'));
        $rejected = array_sum(array_column($recent, 'rejected'));
        $max = (float) config('trik.lab.load.stop_error_rate', 0.01);
        if ($sent > 0 && $rejected / $sent > $max) {
            return sprintf('Stopped: %.1f%% of deliveries rejected in the last 10 s (limit %.1f%%).', 100 * $rejected / $sent, 100 * $max);
        }
        $limit = (int) config('trik.lab.load.stop_real_backlog', 500);
        if ((int) $point['real_backlog'] > $limit) {
            return "Stopped: real sellers' backlog reached {$point['real_backlog']} (limit {$limit}).";
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $series
     * @param  array{stored: int, processed: int, pending: int, first_stored_at: string|null, last_processed_at: string|null}  $stats
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function summary(array $state, array $series, array $stats, array $params): array
    {
        $sending = array_values(array_filter($series, fn (array $p): bool => ($p['phase'] ?? '') === 'send'));
        $seconds = max(1, count($sending));
        $drainSeconds = $stats['first_stored_at'] !== null && $stats['last_processed_at'] !== null
            ? max(0.001, Carbon::parse($stats['first_stored_at'])->diffInMilliseconds(Carbon::parse($stats['last_processed_at']), true) / 1000)
            : null;
        $afterEnd = count(array_filter($series, fn (array $p): bool => ($p['phase'] ?? '') === 'drain'));

        return [
            'asked_rate' => $params['rate'],
            'achieved_rate' => round($state['sent'] / $seconds, 1),
            'seconds' => count($sending),
            'behind_seconds' => $state['behind'],
            'sent' => $state['sent'],
            'accepted' => $state['ok'],
            'rejected' => $state['rejected'],
            'intake_ms' => ['p50' => self::histPct($state['hist'], 0.50), 'p95' => self::histPct($state['hist'], 0.95), 'p99' => self::histPct($state['hist'], 0.99)],
            'stored' => $stats['stored'],
            'processed' => $stats['processed'],
            // over the whole run: capped by the sending rate unless the queue fell behind
            'processed_per_second' => $drainSeconds !== null ? round($stats['processed'] / $drainSeconds, 1) : null,
            // the queue's own speed: the backlog left when sending ended, over the time it took to empty. Only meaningful
            // when the queue fell behind (50+ left); otherwise it kept up, and its top speed wasn't reached.
            'drain_per_second' => ($state['backlog_at_end'] ?? 0) >= 50 && $afterEnd > 0 ? round($state['backlog_at_end'] / $afterEnd, 1) : null,
            'queue_kept_up' => max(array_map(fn (array $p): int => (int) ($p['backlog'] ?? 0), $series) ?: [0]) <= max(1, (int) $params['rate']),
            'backlog_at_end' => $state['backlog_at_end'] ?? null,
            'seconds_to_empty' => $afterEnd,
            'max_backlog' => max(array_map(fn (array $p): int => (int) ($p['backlog'] ?? 0), $series) ?: [0]),
        ];
    }

    private static function bucket(float $ms): int
    {
        foreach (self::BUCKETS as $i => $bound) {
            if ($ms <= $bound) {
                return $i;
            }
        }

        return count(self::BUCKETS);
    }

    /** @param list<int> $hist an upper-bound estimate: the bucket's limit */
    private static function histPct(array $hist, float $p): ?float
    {
        $total = array_sum($hist);
        if ($total === 0) {
            return null;
        }
        $target = (int) ceil($total * $p);
        $seen = 0;
        foreach ($hist as $i => $n) {
            $seen += $n;
            if ($seen >= $target) {
                return (float) (self::BUCKETS[$i] ?? 10000);
            }
        }

        return null;
    }

    /** @param list<float> $sorted */
    private static function pct(array $sorted, float $p): ?float
    {
        if ($sorted === []) {
            return null;
        }

        return $sorted[min(count($sorted) - 1, (int) ceil(count($sorted) * $p) - 1)];
    }
}
