<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\HttpFoundation\Response;

/**
 * A webhook was switched off after failing for days (#285, E14), to the workspace's owners, in the person's
 * language. Queued, after commit. The workspace name is typed by users and the address is the receiver's: plain words, never a link.
 */
final class WebhookDisabledNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** Plain properties with defaults, so a notice queued by the previous release still reads. */
    public string $failingSince = '';

    /** The last answer: an HTTP status, or null when there was none. */
    public ?int $status = null;

    /** Events that never arrived since the first failure; counted up to a limit ($missedCapped). */
    public ?int $missed = null;

    public bool $missedCapped = false;

    public string $timezone = 'Africa/Cairo';

    public function __construct(public readonly string $workspace, public readonly string $address, public readonly int $failures, public readonly string $url)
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
        $ws = MailText::plain($this->workspace);
        $t = 'developer::mail.webhook.';
        $with = ['workspace' => $ws, 'days' => max(1, intdiv((int) config('developer.webhooks.disable_after_hours', 72), 24))];
        $phrase = $this->status !== null ? (Response::$statusTexts[$this->status] ?? '') : '';

        return (new TrikMail(__($t.'title'), $ws))
            ->subject(__($t.'subject', $with))
            ->hello($this->recipientName)
            ->say(__($t.'line', $with))
            ->rows([
                // as text, never a link: UrlForLog already dropped its query and credentials
                ['label' => __($t.'address'), 'value' => MailText::ltr(MailText::line($this->address))],
                ['label' => __($t.'failed'), 'value' => trans_choice($t.'in_a_row', $this->failures, ['count' => number_format($this->failures)])],
                $this->failingSince !== '' ? ['label' => __($t.'since'), 'value' => MailText::moment($this->failingSince, $this->timezone)] : null,
                $this->failingSince !== '' ? ['label' => __($t.'answer'), 'value' => $this->status !== null ? MailText::ltr(trim("{$this->status} {$phrase}")) : __($t.'no_answer')] : null,
                $this->missed !== null ? ['label' => __($t.'missed'), 'value' => __($t.'kept', ['count' => number_format($this->missed).($this->missedCapped ? '+' : ''), 'days' => (int) config('developer.webhooks.retention_days', 30)])] : null,
            ])
            ->say(__($t.'next'))
            ->button(__($t.'action'), $this->url)
            ->footer(__($t.'why', $with), [__($t.'settings') => MailLinks::app('/settings/developers'), __('mail.help') => MailLinks::help('developer-api')]);
    }
}
