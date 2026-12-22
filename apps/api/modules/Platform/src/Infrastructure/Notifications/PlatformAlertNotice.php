<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Modules\Platform\Application\Alerts\QueueLagSource;
use Modules\Platform\Application\Alerts\RedisMemorySource;
use Modules\Platform\Application\Alerts\SchedulerSource;
use Modules\Platform\Application\Alerts\TombstoneKeySource;
use Modules\Platform\Application\Alerts\WebhookBacklogSource;
use Modules\Platform\Application\FailedJobsWatch;
use Modules\Platform\Application\PlatformAlerts;

/**
 * An operational alert to Trik's owner staff: opened, a reminder while it stays open, recovered.
 *
 * Deliberately NOT queued (sent with notifyNow() from the scheduler): it reports that the queue itself is in trouble,
 * so it can't depend on it. Counts, queue names, job class names, and the newest failure's exception class
 * (FailedJobs::exceptionClass). Never a payload or an exception's message: it can quote what a seller or their customer
 * typed, and this email leaves Trik HQ.
 *
 * The other signals (OpsWatch) get their own copy, an English and an Arabic headline, then counts, ages, queue, task and
 * Redis role names only: queue lag, webhook backlog, late scheduled tasks, backups and Redis memory.
 */
final class PlatformAlertNotice extends Notification
{
    /**
     * @param  'opened'|'reminder'|'recovered'  $kind
     * @param  string  $key  a platform_alerts key (PlatformAlerts::RATE, `queue.lag.default`…)
     * @param  array<string, mixed>  $reading  the source's reading (FailedJobsReading::toArray() for failed jobs)
     * @param  string|null  $latestError  the newest failure's exception class
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $key,
        public readonly string $since,
        public readonly array $reading,
        public readonly ?string $latestError = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return str_starts_with($this->key, FailedJobsWatch::FAMILY.'.') ? $this->failedJobsMail() : $this->opsMail();
    }

    private function failedJobsMail(): MailMessage
    {
        $total = $this->key === PlatformAlerts::TOTAL;
        $what = $total ? 'Failed jobs are piling up in the table' : 'Jobs are failing';
        $since = Carbon::parse($this->since)->utc()->format('Y-m-d H:i');
        $mail = (new MailMessage)->greeting('Trik HQ');

        $mail = match ($this->kind) {
            'opened' => $mail->subject("[Trik HQ] Alert: {$what}")->line("{$what} (since {$since} UTC)."),
            'reminder' => $mail->subject("[Trik HQ] Still open: {$what}")->line("{$what}: the alert opened at {$since} UTC and is still open."),
            default => $mail->subject("[Trik HQ] Recovered: {$what}")->line("Back to normal. The alert had been open since {$since} UTC."),
        };

        $mail->line('Failed in the last 5 minutes: '.number_format((int) ($this->reading['failed_last_5m'] ?? 0)));
        foreach ($this->list('by_queue') as $q) {
            $mail->line(sprintf('- queue %s: %s%s', (string) ($q['queue'] ?? '?'), number_format((int) ($q['count'] ?? 0)), ($q['lab'] ?? false) ? ' (System Lab)' : ''));
        }
        foreach ($this->list('top_jobs') as $j) {
            $lab = (int) ($j['lab'] ?? 0);
            $mail->line(sprintf('- %s: %s%s', (string) ($j['job'] ?? 'unknown'), number_format((int) ($j['count'] ?? 0)), $lab > 0 ? " ({$lab} from the System Lab)" : ''));
        }
        if (($this->reading['sampled'] ?? false) === true) {
            $mail->line('(Top jobs counted over the newest '.number_format((int) config('trik.alerts.failed_jobs.sample', 1000)).' failures.)');
        }
        $estimate = $this->reading['total_estimate'] ?? null;
        $mail->line('Failed jobs kept: '.($estimate !== null ? 'about '.number_format((int) $estimate) : 'not estimated yet')
            .', '.number_format((int) ($this->reading['total_bytes'] ?? 0) / 1048576, 1).' MB.');
        if ($this->kind !== 'recovered' && $this->latestError !== null && $this->latestError !== '') {
            $mail->line("Newest error: {$this->latestError} (its message is in Trik HQ only).");
        }

        return $mail->line('Details in Trik HQ → Health. Failed jobs are kept 14 days (queue:prune-failed).');
    }

    /** @return list<array<string, mixed>> */
    private function list(string $key): array
    {
        $items = $this->reading[$key] ?? [];

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    private function opsMail(): MailMessage
    {
        [$en, $ar] = $this->what();
        $since = Carbon::parse($this->since)->utc()->format('Y-m-d H:i');
        $mail = (new MailMessage)->greeting('Trik HQ');
        $mail = match ($this->kind) {
            'opened' => $mail->subject("[Trik HQ] Alert: {$en}")->line("{$en} (since {$since} UTC).")->line("تنبيه: {$ar} (منذ {$since} UTC)."),
            'reminder' => $mail->subject("[Trik HQ] Still open: {$en}")->line("{$en}: the alert opened at {$since} UTC and is still open.")
                ->line("ما زال التنبيه مفتوحًا: {$ar} (منذ {$since} UTC)."),
            default => $mail->subject("[Trik HQ] Recovered: {$en}")->line("Back to normal. The alert had been open since {$since} UTC.")
                ->line("عاد الوضع إلى طبيعته: {$ar}. كان التنبيه مفتوحًا منذ {$since} UTC."),
        };
        foreach ($this->details() as $line) {
            $mail->line($line);
        }

        return $mail->line('Details in Trik HQ → Health. What to check first: docs/runbooks/ops-alerts.md.')
            ->line('التفاصيل في Trik HQ ← Health، وخطوات المراجعة في docs/runbooks/ops-alerts.md.');
    }

    /** @return array{0: string, 1: string} the headline, in English and Arabic */
    private function what(): array
    {
        $subject = (string) ($this->reading['queue'] ?? $this->reading['role'] ?? '');

        return match (true) {
            str_starts_with($this->key, QueueLagSource::FAMILY.'.') => ["Queue {$subject} is falling behind", "طابور {$subject} متأخر في التنفيذ"],
            $this->key === WebhookBacklogSource::KEY => ['Webhook deliveries are piling up', 'الإشعارات الواردة (webhooks) تتراكم دون معالجة'],
            $this->key === SchedulerSource::KEY => ['Scheduled tasks are late', 'مهام مجدولة متأخرة عن موعدها'],
            str_starts_with($this->key, RedisMemorySource::FAMILY.'.') => ["Redis ({$subject}) memory is filling up", "ذاكرة Redis ({$subject}) تقترب من الامتلاء"],
            $this->key === TombstoneKeySource::KEY => ['The tombstone key (TOMBSTONE_KEY) needs attention', 'مفتاح سجلات عدم المراسلة (TOMBSTONE_KEY) يحتاج إلى مراجعة'],
            default => ['Backups need attention', 'النسخ الاحتياطية تحتاج إلى مراجعة'],
        };
    }

    /** @return list<string> counts, ages and names only */
    private function details(): array
    {
        $r = $this->reading;
        $lines = [];
        if (str_starts_with($this->key, QueueLagSource::FAMILY.'.')) {
            $lines[] = 'Oldest job waiting: '.self::age($r['oldest_seconds'] ?? null).'; jobs waiting: '.number_format((int) ($r['pending'] ?? 0)).'.';
        } elseif ($this->key === WebhookBacklogSource::KEY) {
            $lines[] = 'Waiting: '.number_format((int) ($r['pending'] ?? 0)).(($r['capped'] ?? false) === true ? '+' : '')
                .'; the oldest for '.self::age($r['oldest_seconds'] ?? null).'.';
            foreach ($this->list('by_source') as $s) {
                $lines[] = sprintf('- %s: %s waiting, the oldest for %s', (string) ($s['source'] ?? '?'), number_format((int) ($s['pending'] ?? 0)), self::age($s['oldest_seconds'] ?? null));
            }
        } elseif ($this->key === SchedulerSource::KEY) {
            foreach ($this->list('tasks') as $t) {
                $lines[] = sprintf('- %s: %s late', (string) ($t['task'] ?? '?'), self::age($t['overdue_seconds'] ?? null));
            }
            if ($lines === []) {
                $lines[] = 'No critical task is late now.';
            }
        } elseif ($this->key === TombstoneKeySource::KEY) {
            if (($r['key_usable'] ?? false) !== true) {
                $why = match (true) {
                    ($r['key_set'] ?? false) !== true => 'TOMBSTONE_KEY is not set.',
                    ($r['key_error'] ?? null) === 'not-base64' => 'TOMBSTONE_KEY is not valid base64 after "base64:".',
                    default => 'TOMBSTONE_KEY is shorter than 32 bytes.',
                };
                $lines[] = $why.' Customer erasures wait (they can\'t keep the customer\'s opt-outs as tombstones) and are retried.';
            }
            if ((int) ($r['previous_invalid'] ?? 0) > 0) {
                $lines[] = number_format((int) $r['previous_invalid']).' TOMBSTONE_PREVIOUS_KEYS entr'.((int) $r['previous_invalid'] === 1 ? 'y is' : 'ies are').' shorter than 32 bytes and not used.';
            }
            if (($r['legacy_fallback'] ?? false) === true) {
                $lines[] = 'TOMBSTONE_LEGACY_APP_KEY is on: tombstones keyed from APP_KEY still match. Run `php artisan trik:tombstones:rekey --dry-run`;'
                    .' when "No configured key" is 0, set tombstone_legacy_app_key: false.';
            }
            $lines[] = 'Fix it through Ansible (vault: tombstone_key, tombstone_previous_keys, tombstone_legacy_app_key): docs/runbooks/app-key-rotation.md, "Tombstone key".';
        } elseif (str_starts_with($this->key, RedisMemorySource::FAMILY.'.')) {
            $lines[] = sprintf('Used %s MB of %s MB (%s%%), policy %s.', number_format((int) ($r['used_bytes'] ?? 0) / 1048576, 1),
                number_format((int) ($r['max_bytes'] ?? 0) / 1048576, 1), number_format((float) ($r['ratio'] ?? 0) * 100, 1), (string) ($r['policy'] ?? 'unknown'));
        } else {
            $why = ['check_stale' => 'the backup check has stopped', 'not_ok' => 'the backup check found a problem',
                'no_recent_backup' => 'no recent backup', 'no_recent_full' => 'no recent full backup'];
            $reasons = array_values(array_filter(array_map(fn (mixed $k): ?string => is_string($k) ? ($why[$k] ?? null) : null, (array) ($r['reasons'] ?? []))));
            if ($reasons !== []) {
                $lines[] = 'Why: '.implode('; ', $reasons).'.';
            }
            $lines[] = 'Last check: '.self::ago($r['check_age_seconds'] ?? null).'; last backup: '.self::ago($r['last_backup_age_seconds'] ?? null)
                .'; last full backup: '.self::ago($r['last_full_age_seconds'] ?? null).'.';
        }

        return $lines;
    }

    private static function age(mixed $seconds): string
    {
        if (! is_int($seconds)) {
            return 'unknown';
        }

        return match (true) {
            $seconds < 120 => "{$seconds} s",
            $seconds < 7200 => intdiv($seconds, 60).' min',
            default => number_format($seconds / 3600, 1).' h',
        };
    }

    private static function ago(mixed $seconds): string
    {
        return is_int($seconds) ? self::age($seconds).' ago' : 'never';
    }
}
