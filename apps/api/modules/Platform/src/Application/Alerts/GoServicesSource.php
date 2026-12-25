<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use App\Support\Sharding\Catalog;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Platform\Domain\AlertLevel;

/**
 * `go.*`: Redpanda and the Go services (ADR 0017), from their metrics on the internal network. Only where they run
 * (`trik.alerts.go.enabled`, GO_SERVICES): elsewhere there are no keys and nothing is asked.
 *
 * - `go.down`: one of them doesn't answer. warn at once (a release replaces them), alert after 3 minutes.
 * - `go.waiting.messages|statuses|campaigns`: records Redpanda has that nobody finished, from Redpanda itself, so it is known
 *   with the reader down too. What counts is for how long it hasn't caught up: 0 waiting, or under 100 and moving.
 * - `go.dead`: records put aside because nobody could store or read them, in the last 24 hours.
 * - `go.refused`: deliveries answered 503 since the last run. Meta sends them again, so nothing is lost at first.
 * - `go.retries`: for how long PostgreSQL or Redpanda has refused the writer's or the dispatcher's work, run after run.
 * - `go.disk`: free space against the line where Redpanda takes no more records.
 *
 * The services' counters start at 0 when one restarts: a lower count than before is all new.
 */
final class GoServicesSource extends OpsSource
{
    public const string FAMILY = 'go';

    /** what waits: topic and the group that finishes it */
    public const array LANES = [
        'messages' => ['trik.whatsapp.deliveries', 'message-writer'],
        'statuses' => ['trik.whatsapp.statuses', 'message-writer-statuses'],
        'campaigns' => ['trik.whatsapp.sends', 'trik-dispatcher'],
    ];

    public function family(): string
    {
        return self::FAMILY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        if (config('trik.alerts.go.enabled') !== true) {
            return [];
        }

        return ['go.down', ...array_map(fn (string $lane): string => "go.waiting.{$lane}", array_keys(self::LANES)), 'go.dead', 'go.refused', 'go.retries', 'go.disk'];
    }

    /** @return array<string, array<string, mixed>> */
    public function read(): array
    {
        $keys = $this->keys();
        if ($keys === []) {
            return [];
        }
        $before = [];
        foreach (Catalog::table('platform_alerts')->whereIn('key', $keys)->pluck('last_reading', 'key') as $key => $json) {
            $reading = json_decode((string) $json, true);
            $before[(string) $key] = is_array($reading) ? $reading : [];
        }
        $now = now()->getTimestamp();
        $pages = $this->pages();
        $services = array_diff_key($pages, ['redpanda' => true]);

        $down = array_keys(array_filter($pages, fn (?string $page): bool => $page === null));
        $readings = ['go.down' => ['services' => $down, ...self::since($down !== [], $before['go.down'] ?? [], $now)]];

        if (($page = $pages['redpanda']) !== null) {
            $end = self::sums($page, 'redpanda_kafka_max_offset', 'redpanda_topic', 'redpanda_partition');
            $done = self::sums($page, 'redpanda_kafka_consumer_group_committed_offset', 'redpanda_group', 'redpanda_partition');
            foreach (self::LANES as $lane => [$topic, $group]) {
                if (! isset($end[$topic])) {
                    continue; // the topic isn't there: no reading, so the key is unknown
                }
                $finished = 0;
                foreach ($end[$topic] as $partition => $offset) {
                    $finished += min($offset, $done[$group][$partition] ?? 0);
                }
                $pending = (int) (array_sum($end[$topic]) - $finished);
                $last = $before["go.waiting.{$lane}"] ?? [];
                $behind = $pending > 0 && ($pending >= 100 || (int) $finished <= (int) ($last['finished'] ?? -1));
                $readings["go.waiting.{$lane}"] = ['pending' => $pending, 'finished' => (int) $finished, ...self::since($behind, $last, $now)];
            }
            $readings['go.dead'] = $this->dead($end, $before['go.dead'] ?? [], $now);
            $free = self::sum($page, 'redpanda_storage_disk_free_bytes');
            if ($free > 0) {
                $readings['go.disk'] = [
                    'free_bytes' => (int) $free, 'min_bytes' => (int) self::number('go.min_free_bytes', 21_474_836_480),
                    'refusing' => self::sum($page, 'redpanda_storage_disk_free_space_alert') >= 2,
                ];
            }
        }
        if (isset($services['webhook-intake'])) {
            $total = (int) self::sum($services['webhook-intake'], 'trik_intake_answers_total', '/answer="(not_stored|busy)"/');
            $readings['go.refused'] = ['total' => $total, 'count' => self::added($total, $before['go.refused']['total'] ?? null)];
        }
        if (isset($services['message-writer'], $services['dispatcher'])) {
            $totals = [
                'message-writer' => (int) self::sum($services['message-writer'], 'trik_writer_retries_total'),
                'dispatcher' => (int) self::sum($services['dispatcher'], 'trik_dispatcher_database_errors_total'),
            ];
            $last = $before['go.retries'] ?? [];
            $retrying = array_keys(array_filter($totals, fn (int $n, string $service): bool => self::added($n, $last['totals'][$service] ?? null) > 0, ARRAY_FILTER_USE_BOTH));
            $readings['go.retries'] = ['totals' => $totals, 'services' => $retrying, ...self::since($retrying !== [], $last, $now)];
        }

        return $readings;
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        $seconds = (int) ($reading['seconds'] ?? 0);

        return match (true) {
            $key === 'go.down' => ($reading['services'] ?? []) === [] ? AlertLevel::Ok
                : AlertLevel::forValue($current, $seconds, 0, self::number('go.down_alert_seconds', 180), 1),
            $key === 'go.waiting.campaigns' => AlertLevel::forValue($current, $seconds, self::number('go.behind_warn_seconds', 150) * 2, self::number('go.behind_alert_seconds', 300) * 2, 1),
            str_starts_with($key, 'go.waiting.') => AlertLevel::forValue($current, $seconds, self::number('go.behind_warn_seconds', 150), self::number('go.behind_alert_seconds', 300), 1),
            $key === 'go.dead' => ($reading['count'] ?? 0) > 0 ? AlertLevel::Alert : AlertLevel::Ok,
            $key === 'go.refused' => AlertLevel::forValue($current, (int) ($reading['count'] ?? 0), 1, self::number('go.refused_alert', 20), 1),
            $key === 'go.retries' => AlertLevel::forValue($current, $seconds, self::number('go.behind_warn_seconds', 150), self::number('go.behind_alert_seconds', 300), 1),
            // the line over what is free: 1 is where Redpanda refuses, so the alert (at half as much again) leaves time to make room
            default => ($reading['refusing'] ?? false) === true ? AlertLevel::Alert
                : AlertLevel::forValue($current, (int) ($reading['min_bytes'] ?? 0) / max(1, (int) ($reading['free_bytes'] ?? 0)), 1 / 2, 2 / 3, 4 / 7),
        };
    }

    public function remindSeconds(string $key): int
    {
        return $key === 'go.dead' ? 86400 : parent::remindSeconds($key);
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        $names = fn (string $key): array => array_values(array_filter((array) ($reading[$key] ?? []), 'is_string'));

        return array_filter([
            'services' => isset($reading['services']) ? $names('services') : null,
            'topics' => isset($reading['topics']) ? array_keys(array_filter((array) $reading['topics'], fn (mixed $t): bool => is_array($t) && ($t['count'] ?? 0) > 0)) : null,
            'pending' => isset($reading['pending']) ? (int) $reading['pending'] : null,
            'behind_seconds' => isset($reading['seconds']) ? (int) $reading['seconds'] : null,
            'count' => isset($reading['count']) ? (int) $reading['count'] : null,
            'free_bytes' => isset($reading['free_bytes']) ? (int) $reading['free_bytes'] : null,
            'min_bytes' => isset($reading['min_bytes']) ? (int) $reading['min_bytes'] : null,
            'refusing' => isset($reading['refusing']) ? (bool) $reading['refusing'] : null,
        ], fn (mixed $v): bool => $v !== null);
    }

    /** @return array<string, string|null> each one's metrics; null: it doesn't answer */
    private function pages(): array
    {
        $addresses = array_map(strval(...), (array) config('trik.alerts.go.metrics', []));
        $answers = Http::pool(fn (Pool $pool): array => array_map(
            fn (string $name, string $url) => $pool->as($name)->connectTimeout(2)->timeout(5)->get($url), array_keys($addresses), $addresses));
        $pages = [];
        foreach (array_keys($addresses) as $name) {
            $answer = $answers[$name] ?? null; // an exception when nobody answered
            $pages[$name] = $answer instanceof Response && $answer->successful() ? $answer->body() : null;
        }

        return $pages;
    }

    /**
     * New dead records per topic: those of the last run that added any are counted for 24 hours. Redpanda's own count only goes up.
     *
     * @param  array<string, array<string, float>>  $end
     * @param  array<string, mixed>  $before
     * @return array{count: int, topics: array<string, array{total: int, count: int, at: int}>}
     */
    private function dead(array $end, array $before, int $now): array
    {
        $topics = [];
        foreach (self::LANES as [$topic]) {
            $total = (int) array_sum($end["{$topic}.dead"] ?? []);
            $last = $before['topics'][$topic] ?? ['total' => 0, 'count' => 0, 'at' => 0];
            $fresh = self::added($total, (int) $last['total']);
            $count = $now - (int) $last['at'] < 86400 ? (int) $last['count'] : 0;
            $topics[$topic] = ['total' => $total, 'count' => $count + $fresh, 'at' => $fresh > 0 ? $now : (int) $last['at']];
        }

        return ['count' => array_sum(array_column($topics, 'count')), 'topics' => $topics];
    }

    /**
     * How long something has been so, over the runs.
     *
     * @param  array<string, mixed>  $before
     * @return array{since: int|null, seconds: int}
     */
    private static function since(bool $so, array $before, int $now): array
    {
        $since = $so ? (is_int($before['since'] ?? null) ? $before['since'] : $now) : null;

        return ['since' => $since, 'seconds' => $since !== null ? max(0, $now - $since) : 0];
    }

    private static function added(int $total, mixed $before): int
    {
        return match (true) {
            ! is_int($before) => 0, // the first run: what happened before it is not news
            $total < $before => $total,
            default => $total - $before,
        };
    }

    /** One metric's samples added up, those whose labels match only. */
    private static function sum(string $page, string $metric, string $labels = '//'): float
    {
        $sum = 0.0;
        foreach (self::samples($page, $metric) as [$text, $value]) {
            $sum += preg_match($labels, $text) === 1 ? $value : 0;
        }

        return $sum;
    }

    /** @return array<string, array<string, float>> by one label, then by another */
    private static function sums(string $page, string $metric, string $by, string $then): array
    {
        $sums = [];
        foreach (self::samples($page, $metric) as [$text, $value]) {
            if (preg_match('/'.$by.'="([^"]*)"/', $text, $a) === 1 && preg_match('/'.$then.'="([^"]*)"/', $text, $b) === 1) {
                $sums[$a[1]][$b[1]] = ($sums[$a[1]][$b[1]] ?? 0) + $value;
            }
        }

        return $sums;
    }

    /** @return iterable<array{0: string, 1: float}> the labels as text, and the value */
    private static function samples(string $page, string $metric): iterable
    {
        $at = 0;
        while (($at = strpos($page, "\n".$metric, $at)) !== false) {
            $line = substr($page, $at + 1, (int) strcspn($page, "\n", $at + 1));
            $at += 1 + strlen($line);
            if (preg_match('/^'.$metric.'(?:\{(.*)\})? (\S+)/', $line, $m) === 1) {
                yield [$m[1], (float) $m[2]];
            }
        }
    }
}
