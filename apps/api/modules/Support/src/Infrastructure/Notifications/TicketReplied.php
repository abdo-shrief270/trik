<?php

declare(strict_types=1);

namespace Modules\Support\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Trik support answered a seller's request (D1, E11). From the queue, after the reply commits. No text: a link to read it. */
final class TicketReplied extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** Plain properties with defaults, so a notice queued by the previous release still reads. */
    public string $staffName = '';

    public string $workspace = '';

    public string $timezone = 'Africa/Cairo';

    public string $repliedAt = '';

    public bool $solved = false;

    public function __construct(public readonly string $ticketId, public readonly int $number, public readonly string $subject)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $workspace = MailText::plain($this->workspace);
        $staff = MailText::firstName($this->staffName);
        $with = ['number' => $this->number, 'staff' => $staff, 'workspace' => $workspace];

        return (new TrikMail(__('support::mail.replied.title'), $workspace))
            ->subject(__('support::mail.replied.subject', $with))
            ->hello($this->recipientName)
            ->say(__($staff !== '' ? 'support::mail.replied.line_by' : 'support::mail.replied.line', $with))
            ->rows([
                ['label' => __('support::mail.replied.request'), 'value' => MailText::ltr("#{$this->number}").' · '.MailText::line($this->subject)],
                $this->repliedAt !== '' ? ['label' => __('support::mail.replied.replied'), 'value' => MailText::moment($this->repliedAt, $this->timezone)] : null,
                ['label' => __('support::mail.replied.status'), 'value' => __($this->solved ? 'support::mail.replied.solved' : 'support::mail.replied.waiting')],
            ])
            ->button(__('support::mail.replied.action'), MailLinks::app("/support/{$this->ticketId}"))
            ->fine(__('support::mail.replied.answer'))
            ->footer(__($workspace !== '' ? 'support::mail.replied.why_workspace' : 'support::mail.replied.why', $with),
                [__('support::mail.replied.requests') => MailLinks::app('/support'), __('mail.help') => MailLinks::help()]);
    }
}
