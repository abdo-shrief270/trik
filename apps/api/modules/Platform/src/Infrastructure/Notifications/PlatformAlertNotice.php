<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Platform\Application\Alerts\GoServicesSource;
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
 * E15, in the staff member's language: a headline, then counts, ages, queue, task and Redis role names. The other
 * signals (OpsWatch) use the same layout: queue lag, webhook backlog, late scheduled tasks, backups, Redis memory, the Go services.
 */
final class PlatformAlertNotice extends Notification
{
    use ToPerson;

    private const string T = 'platform::mail.alert.';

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
        $kind = in_array($this->kind, ['opened', 'reminder'], true) ? $this->kind : 'recovered';
        $subject = MailText::ltr(MailText::line((string) ($this->reading['queue'] ?? $this->reading['role'] ?? '')));
        $what = $this->what();
        $headline = (string) __(self::T."what.{$what}", ['subject' => $subject]);
        $with = ['what' => $headline, 'since' => MailText::moment($this->since), 'cairo' => MailText::time($this->since, 'Africa/Cairo')];

        return TrikMail::forStaff($kind === 'recovered' ? __(self::T.'recovered.title', $with) : $headline)
            ->subject('[Trik HQ] '.__(self::T."{$kind}.subject", $with))
            ->say(__(self::T."{$kind}.line", $with))
            ->rows($this->rows())
            ->button(__(self::T.'action'), MailLinks::hq('/health'))
            ->fine(__(self::T.'next', ['runbook' => MailText::ltr(match (true) {
                $this->isFailedJobs() => 'docs/runbooks/failed-jobs-alert.md',
                str_starts_with($this->key, GoServicesSource::FAMILY.'.') => 'docs/runbooks/go-services.md',
                default => 'docs/runbooks/ops-alerts.md',
            })]))
            ->footer(__('platform::mail.staff_why'), [__('platform::mail.hq') => MailLinks::hq()]);
    }

    private function isFailedJobs(): bool
    {
        return str_starts_with($this->key, FailedJobsWatch::FAMILY.'.');
    }

    /** The headline's key in lang/<locale>/mail.php. */
    private function what(): string
    {
        return match (true) {
            $this->key === PlatformAlerts::TOTAL => 'failed_total',
            $this->isFailedJobs() => 'failed_rate',
            str_starts_with($this->key, QueueLagSource::FAMILY.'.') => 'queue_lag',
            $this->key === WebhookBacklogSource::KEY => 'webhooks',
            $this->key === SchedulerSource::KEY => 'scheduler',
            str_starts_with($this->key, RedisMemorySource::FAMILY.'.') => 'redis',
            $this->key === TombstoneKeySource::KEY => 'tombstone',
            str_starts_with($this->key, GoServicesSource::FAMILY.'.') => str_replace('.', '_', $this->key),
            default => 'backups',
        };
    }

    /** @return list<array{label: string, value: string, total?: bool}|array{section: string}|null> counts, ages and names only */
    private function rows(): array
    {
        return match ($this->what()) {
            'failed_rate', 'failed_total' => $this->failedJobs(),
            'queue_lag' => [$this->row('oldest', self::age($this->reading['oldest_seconds'] ?? null), true), $this->row('waiting', $this->count('pending'))],
            'webhooks' => $this->webhooks(),
            'scheduler' => $this->tasks(),
            'redis' => [
                $this->row('memory', MailText::ltr(sprintf('%s MB / %s MB (%s%%)', $this->megabytes('used_bytes'), $this->megabytes('max_bytes'), number_format((float) ($this->reading['ratio'] ?? 0) * 100, 1))), true),
                $this->row('policy', $this->name((string) ($this->reading['policy'] ?? 'unknown'))),
            ],
            'tombstone' => $this->tombstone(),
            'go_waiting_messages', 'go_waiting_statuses', 'go_waiting_campaigns' => [$this->row('records', $this->count('pending'), true), $this->row('behind', self::age($this->reading['seconds'] ?? null))],
            'go_down' => [$this->row('silent', $this->names('services'), true), $this->row('since', self::age($this->reading['seconds'] ?? null))],
            'go_retries' => [$this->row('service', $this->names('services'), true), $this->row('since', self::age($this->reading['seconds'] ?? null))],
            'go_dead' => [
                $this->row('put_aside', $this->count('count'), true),
                ...array_map(fn (string $topic): array => ['label' => $this->name($topic), 'value' => number_format((int) ($this->reading['topics'][$topic]['count'] ?? 0))],
                    array_keys(array_filter((array) ($this->reading['topics'] ?? []), fn (mixed $t): bool => is_array($t) && ($t['count'] ?? 0) > 0))),
            ],
            'go_refused' => [$this->row('refused', $this->count('count'), true)],
            'go_disk' => [$this->row('free', MailText::ltr($this->megabytes('free_bytes').' MB'), true), $this->row('refuses_under', MailText::ltr($this->megabytes('min_bytes').' MB'))],
            default => $this->backups(),
        };
    }

    /** @return list<array{label: string, value: string, total?: bool}|array{section: string}|null> */
    private function failedJobs(): array
    {
        $rows = [$this->row('failed', $this->count('failed_last_5m'), true)];
        $queues = $this->list('by_queue');
        if ($queues !== []) {
            $rows[] = ['section' => (string) __(self::T.'by_queue')];
        }
        foreach ($queues as $q) {
            $rows[] = ['label' => $this->name(($q['queue'] ?? '?').(($q['lab'] ?? false) ? ' (System Lab)' : '')), 'value' => number_format((int) ($q['count'] ?? 0))];
        }
        $jobs = $this->list('top_jobs');
        if ($jobs !== []) {
            $sample = ($this->reading['sampled'] ?? false) === true ? ' '.__(self::T.'sampled', ['count' => number_format((int) config('trik.alerts.failed_jobs.sample', 1000))]) : '';
            $rows[] = ['section' => __(self::T.'top_jobs').$sample];
        }
        foreach ($jobs as $j) {
            $lab = (int) ($j['lab'] ?? 0);
            $rows[] = ['label' => $this->name((string) ($j['job'] ?? 'unknown')), 'value' => MailText::ltr(number_format((int) ($j['count'] ?? 0)).($lab > 0 ? " (System Lab: {$lab})" : ''))];
        }
        $estimate = $this->reading['total_estimate'] ?? null;
        $rows[] = ['section' => (string) __(self::T.'kept')];
        $rows[] = $this->row('jobs_kept', $estimate !== null ? (string) __(self::T.'about', ['count' => number_format((int) $estimate)]) : (string) __(self::T.'not_estimated'));
        $rows[] = $this->row('size', MailText::ltr($this->megabytes('total_bytes').' MB'));
        $rows[] = $this->kind !== 'recovered' && $this->latestError !== null && $this->latestError !== '' ? $this->row('error', $this->name($this->latestError)) : null;

        return $rows;
    }

    /** @return list<array{label: string, value: string, total?: bool}|array{section: string}> */
    private function webhooks(): array
    {
        $rows = [
            $this->row('waiting_deliveries', $this->count('pending').(($this->reading['capped'] ?? false) === true ? '+' : ''), true),
            $this->row('oldest', self::age($this->reading['oldest_seconds'] ?? null)),
        ];
        $sources = $this->list('by_source');
        if ($sources !== []) {
            $rows[] = ['section' => (string) __(self::T.'by_source')];
        }
        foreach ($sources as $s) {
            $rows[] = ['label' => $this->name((string) ($s['source'] ?? '?')), 'value' => number_format((int) ($s['pending'] ?? 0)).' · '.self::age($s['oldest_seconds'] ?? null)];
        }

        return $rows;
    }

    /** @return list<array{label: string, value: string, total?: bool}> */
    private function tasks(): array
    {
        $rows = [];
        foreach ($this->list('tasks') as $t) {
            $rows[] = ['label' => $this->name((string) ($t['task'] ?? '?')), 'value' => (string) __(self::T.'late', ['age' => self::age($t['overdue_seconds'] ?? null)])];
        }

        return $rows !== [] ? $rows : [$this->row('late_tasks', (string) __(self::T.'none'))];
    }

    /** @return list<array{label: string, value: string, total?: bool}> */
    private function tombstone(): array
    {
        $r = $this->reading;
        $rows = [];
        if (($r['key_usable'] ?? false) !== true) {
            $why = match (true) {
                ($r['key_set'] ?? false) !== true => 'not_set',
                ($r['key_error'] ?? null) === 'not-base64' => 'not_base64',
                default => 'short',
            };
            $rows[] = ['label' => MailText::ltr('TOMBSTONE_KEY'), 'value' => (string) __(self::T.'tombstone.'.$why)];
            $rows[] = ['label' => (string) __(self::T.'tombstone.erasures'), 'value' => (string) __(self::T.'tombstone.wait')];
        }
        if ((int) ($r['previous_invalid'] ?? 0) > 0) {
            $rows[] = ['label' => MailText::ltr('TOMBSTONE_PREVIOUS_KEYS'), 'value' => trans_choice(self::T.'tombstone.previous', (int) $r['previous_invalid'], ['count' => number_format((int) $r['previous_invalid'])])];
        }
        if (($r['legacy_fallback'] ?? false) === true) {
            $rows[] = ['label' => MailText::ltr('TOMBSTONE_LEGACY_APP_KEY'), 'value' => (string) __(self::T.'tombstone.legacy')];
        }
        $rows[] = ['label' => (string) __(self::T.'tombstone.fix'), 'value' => (string) __(self::T.'tombstone.ansible', ['runbook' => MailText::ltr('docs/runbooks/app-key-rotation.md')])];

        return $rows;
    }

    /** @return list<array{label: string, value: string, total?: bool}|null> */
    private function backups(): array
    {
        $known = ['check_stale', 'not_ok', 'no_recent_backup', 'no_recent_full'];
        $reasons = array_values(array_filter((array) ($this->reading['reasons'] ?? []), fn (mixed $k): bool => in_array($k, $known, true)));

        return [
            $reasons !== [] ? $this->row('why', implode(MailText::rtl() ? '، ' : '; ', array_map(fn (string $k): string => (string) __(self::T.'reasons.'.$k), $reasons)), true) : null,
            $this->row('last_check', self::ago($this->reading['check_age_seconds'] ?? null)),
            $this->row('last_backup', self::ago($this->reading['last_backup_age_seconds'] ?? null)),
            $this->row('last_full', self::ago($this->reading['last_full_age_seconds'] ?? null)),
        ];
    }

    /** @return array{label: string, value: string, total?: bool} */
    private function row(string $label, string $value, bool $total = false): array
    {
        return ['label' => (string) __(self::T.'rows.'.$label), 'value' => $value, ...($total ? ['total' => true] : [])];
    }

    /** @return list<array<string, mixed>> */
    private function list(string $key): array
    {
        $items = $this->reading[$key] ?? [];

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /** Names of services: code, in one line. */
    private function names(string $key): string
    {
        return $this->name(implode(', ', array_filter((array) ($this->reading[$key] ?? []), 'is_string')) ?: '–');
    }

    /** A queue, job, task or source name: code, so left to right. */
    private function name(string $name): string
    {
        return MailText::ltr(MailText::line($name));
    }

    private function count(string $key): string
    {
        return number_format((int) ($this->reading[$key] ?? 0));
    }

    private function megabytes(string $key): string
    {
        return number_format((int) ($this->reading[$key] ?? 0) / 1048576, 1);
    }

    private static function age(mixed $seconds): string
    {
        if (! is_int($seconds)) {
            return (string) __(self::T.'unknown');
        }

        return match (true) {
            $seconds < 120 => (string) __(self::T.'seconds', ['count' => $seconds]),
            $seconds < 7200 => (string) __(self::T.'minutes', ['count' => intdiv($seconds, 60)]),
            default => (string) __(self::T.'hours', ['count' => number_format($seconds / 3600, 1)]),
        };
    }

    private static function ago(mixed $seconds): string
    {
        return (string) (is_int($seconds) ? __(self::T.'ago', ['age' => self::age($seconds)]) : __(self::T.'never'));
    }
}
