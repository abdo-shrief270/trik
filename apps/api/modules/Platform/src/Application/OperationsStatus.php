<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Illuminate\Support\Carbon;

/**
 * Backups and releases (#426, ADR 0013 §8), from the status files the server's own scripts write (a read-only mount):
 * `backup.sh check` → backups.json (every 5 minutes), `backup.sh drill N` → drill.json (monthly, per repository),
 * `deploy.sh` → release.json. Only known fields pass, typed: nothing else in those files ever reaches a response.
 *
 * drill.json has two shapes, both read (a deploy doesn't swap the script and the API at the same instant):
 * `{"drills": [{"repo": 1, "at": "<ISO 8601 UTC>", "seconds": 12.3, "ok": true}, …]}` (the last drill per repository),
 * and the older flat `{"at": <epoch>, "repo": 1, "seconds": 41, "ok": true}` (one drill). `at` may be either form in both.
 */
final class OperationsStatus
{
    /** backups.json is written every 5 minutes: older than this, the checks have stopped. */
    public const int CHECK_STALE_SECONDS = 15 * 60;

    /** pgBackRest numbers repositories 1 to 256; anything else in drill.json is ignored. */
    private const int MAX_REPO = 256;

    /** 10000-01-01T00:00:00Z as an epoch. */
    private const int YEAR_10000 = 253402300800;

    /** @return array{backups: array<string, mixed>|null, drill: array<string, mixed>|null, drills: list<array<string, mixed>>, release: array<string, mixed>} */
    public function snapshot(): array
    {
        $backups = $this->backups();
        $drilled = $this->drilled();

        return ['backups' => $backups, 'drill' => $this->lastDrill($drilled), 'drills' => $this->drills($backups, $drilled), 'release' => $this->release()];
    }

    /**
     * backups.json, typed (also the backups alert's reading, Alerts\BackupsSource); null when missing or unreadable.
     *
     * @return array<string, mixed>|null
     */
    public function backups(): ?array
    {
        $b = $this->read('backups');
        if ($b === null) {
            return null;
        }
        $checked = self::time($b['checked_at'] ?? null);

        return [
            'checked_at' => $checked,
            'stale' => $checked === null || Carbon::parse($checked)->addSeconds(self::CHECK_STALE_SECONDS)->isPast(),
            'ok' => (bool) ($b['ok'] ?? false),
            'problems' => array_values(array_map(fn ($p): string => mb_substr((string) $p, 0, 200), array_filter((array) ($b['problems'] ?? []), 'is_string'))),
            'wal_archive_lag_seconds' => self::int($b['wal_archive_lag_seconds'] ?? null),
            'wal_archive_failing' => (bool) ($b['wal_archive_failing'] ?? false),
            'repos' => array_values(array_map(fn ($r): array => [
                'repo' => (int) ($r['repo'] ?? 0),
                'kind' => ($r['kind'] ?? '') === 'offsite' ? 'offsite' : 'local',
                'backups' => (int) ($r['backups'] ?? 0),
                'ok' => is_bool($r['ok'] ?? null) ? $r['ok'] : null,   // this repository's own check; null from an older script
                'last_full' => self::backup($r['last_full'] ?? null),
                'last_diff' => self::backup($r['last_diff'] ?? null),
            ], array_filter((array) ($b['repos'] ?? []), 'is_array'))),
        ];
    }

    /**
     * One row per repository `backup.sh check` lists (before its first check: per repository drilled), with its last
     * drill. A repository never drilled is due; a drill of a repository no longer configured is not shown.
     *
     * @param  array<string, mixed>|null  $backups
     * @param  array<int, array{repo: int, at: string, seconds: float|null, ok: bool}>  $drilled
     * @return list<array{repo: int, kind: string, at: string|null, seconds: float|null, ok: bool|null, due: bool}>
     */
    private function drills(?array $backups, array $drilled): array
    {
        /** @var array<int, string> $repos repository => kind */
        $repos = [];
        foreach ((array) ($backups['repos'] ?? []) as $r) {
            if (is_array($r) && is_int($r['repo'] ?? null) && $r['repo'] >= 1 && $r['repo'] <= self::MAX_REPO) {
                $repos[$r['repo']] = ($r['kind'] ?? '') === 'offsite' ? 'offsite' : 'local';
            }
        }
        if ($repos === []) {
            // before the first check: repository 1 is the server's own, the others are off-site (backup.sh)
            foreach (array_keys($drilled) as $n) {
                $repos[$n] = $n === 1 ? 'local' : 'offsite';
            }
        }
        ksort($repos);

        $rows = [];
        foreach ($repos as $n => $kind) {
            $d = $drilled[$n] ?? null;
            $rows[] = [
                'repo' => $n, 'kind' => $kind, 'at' => $d['at'] ?? null, 'seconds' => $d['seconds'] ?? null,
                'ok' => $d === null ? null : $d['ok'], 'due' => $this->due($d['at'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * The most recent drill of any repository, as the flat `drill` field older Trik HQ builds read.
     *
     * @param  array<int, array{repo: int, at: string, seconds: float|null, ok: bool}>  $drilled
     * @return array{at: string, repo: int, seconds: int|null, ok: bool, due: bool}|null
     */
    private function lastDrill(array $drilled): ?array
    {
        $last = null;
        foreach ($drilled as $d) {
            if ($last === null || Carbon::parse($d['at'])->greaterThan(Carbon::parse($last['at']))) {
                $last = $d;
            }
        }

        return $last === null ? null : [
            'at' => $last['at'], 'repo' => $last['repo'], 'seconds' => $last['seconds'] === null ? null : (int) round($last['seconds']),
            'ok' => $last['ok'], 'due' => $this->due($last['at']),
        ];
    }

    /**
     * The last drill of each repository in drill.json, either shape. An entry without a repository or a readable time
     * is skipped (so a garbled file reads as "never drilled", which shows as due).
     *
     * @return array<int, array{repo: int, at: string, seconds: float|null, ok: bool}>
     */
    private function drilled(): array
    {
        $file = $this->read('drill');
        if ($file === null) {
            return [];
        }
        $entries = match (true) {
            array_key_exists('drills', $file) => is_array($file['drills']) ? $file['drills'] : [],
            array_key_exists('at', $file) => [$file + ['repo' => 1]],   // the older flat shape: one drill
            default => [],
        };

        $last = [];
        foreach ($entries as $e) {
            if (! is_array($e) || ! is_int($e['repo'] ?? null) || $e['repo'] < 1 || $e['repo'] > self::MAX_REPO) {
                continue;
            }
            $at = self::when($e['at'] ?? null);
            if ($at === null) {
                continue;
            }
            $n = $e['repo'];
            if (! isset($last[$n]) || Carbon::parse($at)->greaterThan(Carbon::parse($last[$n]['at']))) {
                $last[$n] = ['repo' => $n, 'at' => $at, 'seconds' => self::duration($e['seconds'] ?? null), 'ok' => ($e['ok'] ?? false) === true];
            }
        }

        return $last;
    }

    /** No drill within the cadence: monthly plus grace (`trik.ops.drill_every_days` + `drill_grace_days`). */
    private function due(?string $at): bool
    {
        $days = max(1, (int) config('trik.ops.drill_every_days', 30)) + max(0, (int) config('trik.ops.drill_grace_days', 5));

        return $at === null || Carbon::parse($at)->addDays($days)->isPast();
    }

    /** @return array<string, mixed> */
    private function release(): array
    {
        $r = $this->read('release') ?? [];
        $running = config('trik.ops.release');

        return [
            'running' => is_string($running) && $running !== '' ? $running : null,
            'live' => self::tag($r['live'] ?? null),
            'previous' => self::tag($r['previous'] ?? null),
            'history' => array_values(array_map(fn ($h): array => [
                'tag' => self::tag($h['tag'] ?? null),
                'from' => self::tag($h['from'] ?? null),
                'outcome' => in_array($h['outcome'] ?? null, ['live', 'rolled_back', 'not_rolled_back', 'pull_failed', 'migration_failed'], true) ? $h['outcome'] : 'unknown',
                'at' => self::time($h['at'] ?? null),
                'seconds' => self::int($h['seconds'] ?? null),
                'migrations' => array_values(array_filter((array) ($h['migrations'] ?? []), fn ($m): bool => is_string($m) && preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_\w{1,150}$/', $m) === 1)),
            ], array_slice(array_filter((array) ($r['history'] ?? []), 'is_array'), 0, 30))),
        ];
    }

    /** @return array<string, mixed>|null */
    private function read(string $name): ?array
    {
        $path = rtrim((string) config('trik.ops.status_dir'), '/')."/{$name}.json";
        if (! is_file($path) || filesize($path) > 256 * 1024) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }

    /** @return array{at: string|null, seconds: int|null, size_bytes: int|null, stored_bytes: int|null}|null */
    private static function backup(mixed $b): ?array
    {
        return is_array($b) ? [
            'at' => self::time($b['at'] ?? null), 'seconds' => self::int($b['seconds'] ?? null),
            'size_bytes' => self::int($b['size_bytes'] ?? null), 'stored_bytes' => self::int($b['stored_bytes'] ?? null),
        ] : null;
    }

    /** An epoch before the year 10000: Carbon can't create a larger one, nor parse back the five-digit year it writes. */
    private static function time(mixed $epoch): ?string
    {
        return is_int($epoch) && $epoch > 0 && $epoch < self::YEAR_10000 ? Carbon::createFromTimestampUTC($epoch)->toIso8601String() : null;
    }

    /** An epoch (the older scripts) or an ISO 8601 time with its offset (`2026-12-13T02:00:00Z`), as ISO 8601 UTC. */
    private static function when(mixed $v): ?string
    {
        if (is_int($v)) {
            return self::time($v);
        }
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $v) !== 1) {
            return null;
        }
        try {
            $t = Carbon::parse($v)->utc();
        } catch (\Throwable) {
            return null;
        }

        return self::time($t->getTimestamp());
    }

    /** Seconds to 0.1 s; a negative, absurd (over a week) or non-number value is unknown. */
    private static function duration(mixed $v): ?float
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v) && $v >= 0 && $v <= 7 * 86400 ? round((float) $v, 1) : null;
    }

    private static function int(mixed $v): ?int
    {
        return is_int($v) ? $v : null;
    }

    private static function tag(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9._-]{1,128}$/', $v) === 1 ? $v : null;
    }
}
