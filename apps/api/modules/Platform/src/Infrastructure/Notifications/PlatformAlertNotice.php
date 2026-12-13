<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Modules\Platform\Application\PlatformAlerts;

/**
 * An operational alert to Trik's owner staff: opened, a reminder while it stays open, recovered.
 *
 * Deliberately NOT queued (sent with notifyNow() from the scheduler): it reports that the queue itself is in trouble,
 * so it can't depend on it. Counts, queue names, job class names, and the newest failure's exception class
 * (FailedJobs::exceptionClass). Never a payload or an exception's message: it can quote what a seller or their customer
 * typed, and this email leaves Trik HQ.
 */
final class PlatformAlertNotice extends Notification
{
    /**
     * @param  'opened'|'reminder'|'recovered'  $kind
     * @param  string  $key  PlatformAlerts::RATE or ::TOTAL
     * @param  array<string, mixed>  $reading  FailedJobsReading::toArray()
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
}
