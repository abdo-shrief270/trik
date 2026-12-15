<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A scheduled report (#227) with its CSV attached, in Arabic and English, from the queue. */
final class ScheduledReportNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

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
        $ws = DailyDigestNotice::plain($this->workspace);
        [$ar, $en] = match ($this->report) {
            'dashboard' => ['لوحة المتابعة', 'Dashboard'],
            'funnel' => ['مسار الطلبات', 'Order funnel'],
            'agents' => ['أداء الفريق', 'Agent performance'],
            'campaigns' => ['نتائج الحملات', 'Campaign results'],
            default => ['تكلفة الرسايل', 'Message costs'],
        };

        return (new MailMessage)
            ->subject("{$ws} · {$ar} {$this->from} – {$this->to} / {$en}")
            ->greeting('أهلاً،')
            ->line("مرفق تقرير {$ar} من {$this->from} لـ {$this->to} (ملف CSV يفتح في Excel).")
            ->line('---')
            ->line("Attached: {$en}, {$this->from} to {$this->to} (a CSV file that opens in Excel).")
            ->attachData($this->csv, $this->filename, ['mime' => 'text/csv']);
    }
}
