<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;
use Closure;
use Illuminate\Support\Carbon;
use Modules\Platform\Application\Alerts\AlertSource;
use Modules\Platform\Application\Alerts\AlertSources;
use Modules\Platform\Application\Alerts\SourceUnreadable;
use Modules\Platform\Application\Alerts\TombstoneKeySource;
use Modules\Platform\Domain\AlertLevel;
use stdClass;
use Throwable;

/**
 * Operational alert state, one row per signal in platform_alerts (catalog). Each run of `platform:watch`:
 *
 * 1. stores the reading and when it was taken;
 * 2. moves the state when the rule says so, by compare-and-set on (state, since): a run that loses the race does
 *    nothing more;
 * 3. tells staff (AlertChannels): when an alert opens, again every reminder interval while it stays open, and once
 *    when it closes (to warn or ok) if anyone had been told it opened. `notified_at` records the last notice that at
 *    least one channel took; when every channel failed it stays as it was, and the next run tries again.
 *
 * The hold (no flapping emails): an alert someone was told about stays open for at least `$holdSeconds` after the
 * last notice. A reading under the recovery line during the hold changes nothing and sends nothing; a re-cross is the
 * same alert (no second "opened"). After the hold, a reading still under the line closes it with one "recovered".
 * Every notice is followed by at least a hold before the next one, except "recovered" → "opened", so a signal that
 * flaps sends each owner at most 2 emails in any hold-long window. An alert nobody was told about closes at once.
 *
 * `warn` never notifies. The scheduler runs the watch on one server without overlapping; the compare-and-set claims
 * keep two runs from sending the same notice anyway.
 *
 * A source that can't be read (unknown()) changes no state and sends nothing: an open alert stays open, unreminded, and
 * its reading says `unknown` until the next good read.
 */
final class PlatformAlerts
{
    public const string RATE = 'failed_jobs.rate';

    public const string TOTAL = 'failed_jobs.total';

    /** checked_at older than this: the watch isn't running (the scheduler's overdue grace + one minute) */
    public const int STALE_SECONDS = SystemHealth::GRACE_SECONDS + 60;

    public function __construct(private readonly AlertChannels $channels) {}

    /**
     * @param  Closure(AlertLevel): AlertLevel  $rule  the next state from the current one
     * @param  array<string, mixed>  $reading  counts and names only
     * @param  int  $holdSeconds  how long an alert stays open after its last notice, whatever the readings
     * @param  Closure(): ?string  $latestError  for the email, read only when one is sent
     * @return AlertLevel the state after this run
     */
    public function check(string $key, Closure $rule, array $reading, int $remindAfterSeconds, int $holdSeconds, Closure $latestError): AlertLevel
    {
        $now = self::stamp(now());
        $json = (string) json_encode($reading, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $new = Catalog::connection()->affectingStatement(
            "insert into platform_alerts (key, state, since, last_reading, checked_at, updated_at) values (?, 'ok', ?, ?::jsonb, ?, ?) on conflict (key) do nothing",
            [$key, $now, $json, $now, $now],
        ) > 0;
        /** @var stdClass $row */
        $row = Catalog::select(
            "update platform_alerts set last_reading = ?::jsonb, checked_at = ? where key = ? returning state, since, notified_at, coalesce(old.last_reading->>'unknown', 'false') as was_unknown",
            [$json, $now, $key],
        )[0];
        if ($new || $row->was_unknown === 'true') {
            Live::staff('health');
        }
        $current = AlertLevel::from((string) $row->state);
        $since = (string) $row->since;
        $notifiedAt = $row->notified_at !== null ? (string) $row->notified_at : null;
        $next = $rule($current);
        $held = $current === AlertLevel::Alert && $next !== AlertLevel::Alert && $notifiedAt !== null
            && Carbon::parse($notifiedAt)->addSeconds($holdSeconds)->greaterThan(now());
        if ($held) {
            $next = AlertLevel::Alert; // still in the hold: no close, no notice
        }

        if ($next !== $current) {
            $moved = Catalog::select(
                'update platform_alerts set state = ?, since = ?, notified_at = null, updated_at = ? where key = ? and state = ? and since = ? returning key',
                [$next->value, $now, $now, $key, $current->value, $since],
            );
            if ($moved === []) {
                return $next; // another run moved it first, and tells
            }
            Live::staff('health');
            if ($current === AlertLevel::Alert && $notifiedAt !== null) {
                $this->channels->notify('recovered', $key, $since, $reading, $latestError);
            }
            if ($next === AlertLevel::Alert) {
                $this->tell('opened', $key, $now, null, $reading, $latestError);
            }

            return $next;
        }

        if ($current === AlertLevel::Alert) {
            if ($notifiedAt === null) {
                $this->tell('opened', $key, $since, null, $reading, $latestError); // nobody was told yet: try again
            } elseif (! $held && Carbon::parse($notifiedAt)->addSeconds($remindAfterSeconds)->lessThanOrEqualTo(now())) {
                $this->tell('reminder', $key, $since, $notifiedAt, $reading, $latestError);
            }
        }

        return $current;
    }

    /**
     * A key whose source couldn't be read this run: neither ok nor alert. Its state, since and notices stay as they
     * were; the reading becomes `{"unknown": true, "error": <class>, "reason": <SourceUnreadable's message>}`.
     *
     * @return array{state: AlertLevel, fresh: bool} the stored state, and whether the key was readable on the run before
     *                                               (the watch logs an unreadable source once, not every minute)
     */
    public function unknown(string $key, Throwable $error): array
    {
        $now = self::stamp(now());
        $json = (string) json_encode([
            'unknown' => true, 'error' => $error::class,
            'reason' => $error instanceof SourceUnreadable ? mb_substr($error->getMessage(), 0, 200) : null,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        Catalog::connection()->insert(
            "insert into platform_alerts (key, state, since, last_reading, checked_at, updated_at) values (?, 'ok', ?, '{}'::jsonb, ?, ?) on conflict (key) do nothing",
            [$key, $now, $now, $now],
        );
        /** @var stdClass $row */
        $row = Catalog::select(
            "update platform_alerts p set last_reading = ?::jsonb, checked_at = ?
             from (select key, coalesce(last_reading->>'unknown', 'false') as was from platform_alerts where key = ? for update) o
             where p.key = o.key returning p.state, o.was",
            [$json, $now, $key],
        )[0];

        $fresh = $row->was !== 'true';
        if ($fresh) {
            Live::staff('health');
        }

        return ['state' => AlertLevel::from((string) $row->state), 'fresh' => $fresh];
    }

    /**
     * Every operational signal but failed jobs (their own banner: failedJobsSnapshot()), for Trik HQ's health page:
     * stored rows only, never a new measurement. Only the keys the sources keep now (a queue taken out of the
     * configuration drops out), loudest first: alert, unknown, warn, ok. A key appears after its first run.
     *
     * @return list<array<string, mixed>>
     */
    public function snapshot(): array
    {
        /** @var array<string, AlertSource> $sources */
        $sources = [];
        foreach (app(AlertSources::class)->all() as $source) {
            // failed jobs have their own banner; the tombstone key isn't in the admin app's families yet (email only)
            if ($source->family() === FailedJobsWatch::FAMILY || $source->family() === TombstoneKeySource::KEY) {
                continue;
            }
            foreach ($source->keys() as $key) {
                $sources[$key] = $source;
            }
        }
        if ($sources === []) {
            return [];
        }

        $alerts = [];
        foreach (Catalog::table('platform_alerts')->whereIn('key', array_keys($sources))->get() as $row) {
            /** @var stdClass $row */
            $source = $sources[(string) $row->key];
            $alerts[] = self::present($row, $source);
        }
        $rank = ['alert' => 3, 'unknown' => 2, 'warn' => 1, 'ok' => 0];
        usort($alerts, fn (array $a, array $b): int => [$rank[$b['state']] ?? 0, $a['key']] <=> [$rank[$a['state']] ?? 0, $b['key']]);

        return $alerts;
    }

    /** @return array<string, mixed> */
    private static function present(stdClass $row, AlertSource $source): array
    {
        $key = (string) $row->key;
        $reading = self::decode($row->last_reading);
        $unknown = ($reading['unknown'] ?? false) === true;
        $checkedAt = Carbon::parse((string) $row->checked_at);
        $closes = null;
        if (! $unknown && $row->state === AlertLevel::Alert->value && $row->notified_at !== null
            && $source->rule($key, AlertLevel::Alert, $reading) !== AlertLevel::Alert) {
            $until = Carbon::parse((string) $row->notified_at)->addSeconds($source->holdSeconds($key))->utc();
            $closes = $until->greaterThan($checkedAt) ? $until : null;
        }
        $family = $source->family();

        return [
            'key' => $key,
            'family' => str_replace('.', '_', $family),
            'subject' => $key === $family ? null : substr($key, strlen($family) + 1),
            // an open alert stays "alert" while unreadable: it is still open, and still holds the alert URL failing
            'state' => $unknown && $row->state !== AlertLevel::Alert->value ? 'unknown' : (string) $row->state,
            'readable' => ! $unknown,
            'reason' => $unknown && is_string($reading['reason'] ?? null) ? $reading['reason'] : null,
            'since' => self::iso($row->since),
            'checked_at' => $checkedAt->utc()->toIso8601String(),
            'stale' => $checkedAt->lt(now()->subSeconds(self::STALE_SECONDS)),
            'notified_at' => $row->notified_at !== null ? self::iso($row->notified_at) : null,
            'held' => $closes !== null,
            'closes_after' => $closes?->toIso8601String(),
            'reading' => $unknown ? null : $source->present($reading),
            // why it is in this state (ui-refresh H11): the reading over a line, an alert kept open by its hold, or no reading
            'cause' => match (true) {
                $unknown => 'unreadable',
                $closes !== null => 'held',
                $row->state === AlertLevel::Alert->value => 'over_alert_line',
                $row->state === AlertLevel::Warn->value => 'over_warn_line',
                default => null,
            },
        ];
    }

    /**
     * The failed-jobs watch's last reading for Trik HQ's health page: stored rows only, never a new measurement.
     *
     * @return array<string, mixed>|null null before the watch's first run
     */
    public function failedJobsSnapshot(): ?array
    {
        $rows = Catalog::table('platform_alerts')->whereIn('key', [self::RATE, self::TOTAL])->get()->keyBy('key');
        $rate = $rows->get(self::RATE);
        if (! $rate instanceof stdClass) {
            return null;
        }
        $total = $rows->get(self::TOTAL);
        $r = self::decode($rate->last_reading);
        $t = $total instanceof stdClass ? self::decode($total->last_reading) : [];
        $checkedAt = Carbon::parse((string) $rate->checked_at);
        $rateCloses = self::heldUntil($rate, self::RATE, $r);
        $totalCloses = $total instanceof stdClass ? self::heldUntil($total, self::TOTAL, $t) : null;

        return [
            'state' => (string) $rate->state,
            'since' => self::iso($rate->since),
            'checked_at' => $checkedAt->utc()->toIso8601String(),
            'stale' => $checkedAt->lt(now()->subSeconds(self::STALE_SECONDS)),
            'notified_at' => $rate->notified_at !== null ? self::iso($rate->notified_at) : null,
            'held' => $rateCloses !== null,
            'closes_after' => $rateCloses?->toIso8601String(),
            'failed_last_5m' => (int) ($r['failed_last_5m'] ?? 0),
            'by_queue' => array_map(fn (array $q): array => [
                'queue' => (string) ($q['queue'] ?? ''), 'count' => (int) ($q['count'] ?? 0), 'lab' => (bool) ($q['lab'] ?? false),
            ], self::items($r['by_queue'] ?? [])),
            'top_jobs' => array_slice(array_map(fn (array $j): array => [
                'job' => (string) ($j['job'] ?? 'unknown'), 'count' => (int) ($j['count'] ?? 0), 'lab' => (int) ($j['lab'] ?? 0),
            ], self::items($r['top_jobs'] ?? [])), 0, 3),
            'sampled' => (bool) ($r['sampled'] ?? false),
            'total_state' => $total instanceof stdClass && $total->state === AlertLevel::Alert->value ? 'alert' : 'ok',
            'total_estimate' => isset($t['total_estimate']) ? (int) $t['total_estimate'] : null,
            'total_bytes' => (int) ($t['total_bytes'] ?? 0),
            'total_held' => $totalCloses !== null,
            'total_closes_after' => $totalCloses?->toIso8601String(),
        ];
    }

    /**
     * When an alert is open only because of the hold, the earliest time it may close: the last notice plus the hold.
     * Null otherwise. "Held" is what check() decided at the last run: open, someone was told, the reading already under
     * the recovery line, and the hold not over yet. The next run after that time closes it if the reading stays under.
     *
     * @param  array<string, mixed>  $reading
     */
    private static function heldUntil(stdClass $row, string $key, array $reading): ?Carbon
    {
        if ($row->state !== AlertLevel::Alert->value || $row->notified_at === null
            || FailedJobsWatch::next($key, AlertLevel::Alert, $reading) === AlertLevel::Alert) {
            return null;
        }
        $until = Carbon::parse((string) $row->notified_at)->addSeconds(FailedJobsWatch::hold())->utc();

        return $until->greaterThan(Carbon::parse((string) $row->checked_at)) ? $until : null;
    }

    /**
     * Claims the notice (compare-and-set on notified_at), sends it, and gives the claim back when no channel took it.
     *
     * @param  'opened'|'reminder'  $kind
     * @param  array<string, mixed>  $reading
     * @param  Closure(): ?string  $latestError
     */
    private function tell(string $kind, string $key, string $since, ?string $notifiedAt, array $reading, Closure $latestError): void
    {
        $claim = self::stamp(now());
        $claimed = Catalog::select(
            "update platform_alerts set notified_at = ?, updated_at = ? where key = ? and state = 'alert' and since = ? and notified_at is not distinct from ?::timestamptz returning key",
            [$claim, $claim, $key, $since, $notifiedAt],
        );
        if ($claimed === []) {
            return;
        }
        if (! $this->channels->notify($kind, $key, $since, $reading, $latestError)) {
            Catalog::connection()->update(
                'update platform_alerts set notified_at = ?::timestamptz where key = ? and notified_at = ?',
                [$notifiedAt, $key, $claim],
            );
        }
    }

    private static function stamp(Carbon $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }

    private static function iso(mixed $at): string
    {
        return Carbon::parse((string) $at)->utc()->toIso8601String();
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? $data : [];
    }

    /** @return list<array<mixed>> */
    private static function items(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }
}
