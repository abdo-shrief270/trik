<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Analytics\Application\Digest;

/** A scheduled report (#227) with its CSV attached (E8), in the person's language, from the queue. */
final class ScheduledReportNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** Plain properties with defaults, so a notice queued by the previous release still reads. */
    public string $setBy = '';

    /** @var array<string, int> the funnel's totals (stage => orders); empty for the other reports */
    public array $summary = [];

    public function __construct(
        public readonly string $workspace,
        public readonly string $report,
        public readonly string $frequency,
        public readonly string $from,
        public readonly string $to,
        public readonly string $filename,
        public readonly string $csv,
    ) {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $ws = MailText::plain($this->workspace);
        $t = 'analytics::mail.report.';
        $report = in_array($this->report, ['dashboard', 'funnel', 'agents', 'campaigns'], true) ? $this->report : 'costs';
        $frequency = $this->frequency === 'monthly' ? 'monthly' : 'weekly';
        $setBy = MailText::plain($this->setBy);
        $with = ['workspace' => $ws, 'report' => __($t."names.{$report}"), 'name' => __($t."in_text.{$report}"), 'range' => MailText::range($this->from, $this->to), 'by' => $setBy,
            'when' => __($t."when.{$frequency}", ['time' => sprintf('%02d:00', Digest::hour())])];
        $n = fn (string $stage): string => number_format($this->summary[$stage] ?? 0);
        $placed = $this->summary['placed'] ?? 0;
        $decided = ($this->summary['confirmed'] ?? 0) + ($this->summary['cancelled'] ?? 0);
        $path = ['dashboard' => '', 'funnel' => '/funnel', 'agents' => '/agents', 'campaigns' => '/campaigns', 'costs' => '/costs'][$report];

        return (new TrikMail(__($t."title.{$frequency}", $with), $ws))
            ->subject(__($t.'subject', $with))
            ->hello($this->recipientName)
            ->say(__($t.'line', $with))
            ->file($this->filename, __($t.'file', ['size' => number_format(max(1, (int) ceil(strlen($this->csv) / 1024)))]))
            ->rows($this->summary === [] ? [] : [
                ['label' => __($t.'placed'), 'value' => $n('placed')],
                // the share of decided orders, as in the digest and the report itself
                ['label' => __($t.'confirmed'), 'value' => $n('confirmed').($decided > 0 ? ' · '.round($this->summary['confirmed'] / $decided * 100).'%' : '')],
                ['label' => __($t.'shipped'), 'value' => $n('shipped')],
                ['label' => __($t.'delivered'), 'value' => $n('delivered').($placed > 0 ? ' · '.__($t.'of_placed', ['share' => round($this->summary['delivered'] / $placed * 100).'%']) : '')],
                ['label' => __($t.'refused'), 'value' => $n('refused')],
            ])
            ->button(__($t.'action'), MailLinks::app('/reports'.$path))
            ->footer(__($t.($setBy !== '' ? 'why_by' : 'why'), $with), [
                __('analytics::mail.settings') => MailLinks::app('/settings/report-emails'),
                __('mail.help') => MailLinks::help(),
            ])
            ->attachData($this->csv, $this->filename, ['mime' => 'text/csv']);
    }
}
