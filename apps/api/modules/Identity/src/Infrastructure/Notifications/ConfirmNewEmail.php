<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The link that confirms a new email (S1), sent to the new address only. It opens the web app, which posts the token
 * back (`POST /v1/auth/email/confirm`). From the queue, after the request commits, in the person's language.
 */
final class ConfirmNewEmail extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public readonly string $url, public readonly int $minutes)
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
        return (new TrikMail(__('identity::mail.change_email.title')))
            ->subject(__('identity::mail.change_email.subject'))
            ->hello($this->recipientName)
            ->say(__('identity::mail.change_email.line'))
            ->button(__('identity::mail.change_email.action'), $this->url)
            ->copyLink(__('identity::mail.change_email.expires', ['count' => $this->minutes]), $this->url)
            ->fine(__('identity::mail.change_email.ignore'))
            ->footer(__('identity::mail.change_email.why', ['email' => MailText::ltr($this->address($notifiable))]),
                [__('mail.help') => MailLinks::help(), __('mail.privacy') => MailLinks::privacy()]);
    }
}
