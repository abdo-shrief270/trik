<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Illuminate\Support\Carbon;

/**
 * Backups and releases (#426, ADR 0013 §8), from the status files the server's own scripts write (a read-only mount):
 * `backup.sh check` → backups.json (every 5 minutes), `backup.sh drill` → drill.json (monthly), `deploy.sh` →
 * release.json. Only known fields pass, typed: nothing else in those files ever reaches a response.
 */
final class OperationsStatus
{
    /** backups.json is written every 5 minutes: older than this, the checks have stopped. */
    public const int CHECK_STALE_SECONDS = 15 * 60;

    /** A restore drill is due after this long. */
    public const int DRILL_DUE_DAYS = 35;

    /** @return array{backups: array<string, mixed>|null, drill: array<string, mixed>|null, release: array<string, mixed>} */
    public function snapshot(): array
    {
        return ['backups' => $this->backups(), 'drill' => $this->drill(), 'release' => $this->release()];
    }

    /** @return array<string, mixed>|null */
    private function backups(): ?array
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
                'last_full' => self::backup($r['last_full'] ?? null),
                'last_diff' => self::backup($r['last_diff'] ?? null),
            ], array_filter((array) ($b['repos'] ?? []), 'is_array'))),
        ];
    }

    /** @return array<string, mixed>|null */
    private function drill(): ?array
    {
        $d = $this->read('drill');
        if ($d === null) {
            return null;
        }
        $at = self::time($d['at'] ?? null);

        return [
            'at' => $at, 'repo' => (int) ($d['repo'] ?? 1), 'seconds' => self::int($d['seconds'] ?? null), 'ok' => (bool) ($d['ok'] ?? false),
            'due' => $at === null || Carbon::parse($at)->addDays(self::DRILL_DUE_DAYS)->isPast(),
        ];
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

    private static function time(mixed $epoch): ?string
    {
        return is_int($epoch) && $epoch > 0 ? Carbon::createFromTimestampUTC($epoch)->toIso8601String() : null;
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
