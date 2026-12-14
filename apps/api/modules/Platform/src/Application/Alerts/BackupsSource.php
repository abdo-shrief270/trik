<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use Illuminate\Support\Carbon;
use Modules\Platform\Application\OperationsStatus;
use Modules\Platform\Domain\AlertLevel;

/**
 * `backups.stale`, from backups.json (`backup.sh check` writes it every 5 minutes; OperationsStatus reads it). Alert when:
 * - the check stopped: its `checked_at` is over 30 minutes old (15 → warn);
 * - the check found a problem (`ok` false: WAL archiving failing, a repository unreachable…);
 * - no backup of any kind in 36 hours (26 → warn): a daily differential was missed;
 * - no full backup in 8 days: the Sunday full was missed.
 * It closes as soon as none holds (after the hold); reminders once a day.
 *
 * Only where the status folder is mounted (production): elsewhere there are no keys. Mounted but without a readable
 * backups.json: unknown, never ok and never alert.
 */
final class BackupsSource extends OpsSource
{
    public const string KEY = 'backups.stale';

    public function __construct(private readonly OperationsStatus $status) {}

    public function family(): string
    {
        return self::KEY;
    }

    /** @return list<string> */
    public function keys(): array
    {
        $dir = (string) config('trik.ops.status_dir');

        return $dir !== '' && is_dir($dir) ? [self::KEY] : [];
    }

    /** @return array<string, array<string, mixed>> */
    public function read(): array
    {
        $b = $this->status->backups();
        if ($b === null) {
            throw new SourceUnreadable('backups.json is missing or unreadable');
        }
        $now = now();
        $age = fn (?string $at): ?int => $at !== null ? max(0, (int) Carbon::parse($at)->diffInSeconds($now)) : null;
        $lastAny = null;
        $lastFull = null;
        foreach ((array) ($b['repos'] ?? []) as $repo) {
            if (! is_array($repo)) {
                continue;
            }
            foreach (['last_full', 'last_diff'] as $kind) {
                $at = is_array($repo[$kind] ?? null) && is_string($repo[$kind]['at'] ?? null) ? $repo[$kind]['at'] : null;
                if ($at === null) {
                    continue;
                }
                $lastAny = $lastAny === null || $at > $lastAny ? $at : $lastAny;
                if ($kind === 'last_full') {
                    $lastFull = $lastFull === null || $at > $lastFull ? $at : $lastFull;
                }
            }
        }
        $checkedAt = is_string($b['checked_at'] ?? null) ? $b['checked_at'] : null;
        $reading = [
            'checked_at' => $checkedAt, 'check_age_seconds' => $age($checkedAt),
            'ok' => ($b['ok'] ?? false) === true, 'problems' => count((array) ($b['problems'] ?? [])),
            'last_backup_at' => $lastAny, 'last_backup_age_seconds' => $age($lastAny),
            'last_full_at' => $lastFull, 'last_full_age_seconds' => $age($lastFull),
        ];
        $reading['reasons'] = self::reasons($reading);

        return [self::KEY => $reading];
    }

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel
    {
        if (self::reasons($reading) !== []) {
            return AlertLevel::Alert;
        }
        $check = $reading['check_age_seconds'] ?? null;
        $backup = $reading['last_backup_age_seconds'] ?? null;

        return (is_int($check) && $check >= self::number('backups.check_warn_minutes', 15) * 60)
            || (is_int($backup) && $backup >= self::number('backups.backup_warn_hours', 26) * 3600)
            ? AlertLevel::Warn : AlertLevel::Ok;
    }

    public function remindSeconds(string $key): int
    {
        return max(1, (int) self::number('backups.reminder_hours', 24)) * 3600;
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array
    {
        $int = fn (string $k): ?int => is_int($reading[$k] ?? null) ? $reading[$k] : null;
        $str = fn (string $k): ?string => is_string($reading[$k] ?? null) ? $reading[$k] : null;

        return [
            'checked_at' => $str('checked_at'), 'check_age_seconds' => $int('check_age_seconds'),
            'ok' => (bool) ($reading['ok'] ?? false), 'problems' => (int) ($reading['problems'] ?? 0),
            'last_backup_at' => $str('last_backup_at'), 'last_backup_age_seconds' => $int('last_backup_age_seconds'),
            'last_full_at' => $str('last_full_at'), 'last_full_age_seconds' => $int('last_full_age_seconds'),
            'reasons' => self::reasons($reading),
        ];
    }

    /**
     * Why the alert is open (empty: it isn't): `check_stale`, `not_ok`, `no_recent_backup`, `no_recent_full`. A time
     * that is missing counts as too old.
     *
     * @param  array<string, mixed>  $reading
     * @return list<string>
     */
    public static function reasons(array $reading): array
    {
        $older = fn (string $k, int|float $limit): bool => ! is_int($reading[$k] ?? null) || $reading[$k] >= $limit;

        return array_keys(array_filter([
            'check_stale' => $older('check_age_seconds', self::number('backups.check_alert_minutes', 30) * 60),
            'not_ok' => ($reading['ok'] ?? false) !== true,
            'no_recent_backup' => $older('last_backup_age_seconds', self::number('backups.backup_alert_hours', 36) * 3600),
            'no_recent_full' => $older('last_full_age_seconds', self::number('backups.full_alert_hours', 192) * 3600),
        ]));
    }
}
