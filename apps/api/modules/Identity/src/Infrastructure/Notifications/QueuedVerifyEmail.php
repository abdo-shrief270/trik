<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\TrikMail;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Identity\Infrastructure\Models\User;

/**
 * Sent from the queue, after the sign-up transaction commits: a slow or failing mail
 * server must never fail a sign-up (it did: SMTP down meant a 500 on /auth/register).
 */
final class QueuedVerifyEmail extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct()
    {
        $this->afterCommit();
    }

    /**
     * E1, in the person's language (#89): Laravel switches to it while sending (User::preferredLocale()).
     *
     * @param  User  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        $url = $this->verificationUrl($notifiable);

        return (new TrikMail(__('identity::mail.verify.title')))
            ->subject(__('identity::mail.verify.subject'))
            ->hello((string) $notifiable->name)
            ->say(__('identity::mail.verify.line'))
            ->button(__('identity::mail.verify.action'), $url)
            ->copyLink(__('identity::mail.verify.expires', ['count' => (int) config('auth.verification.expire', 60)]), $url)
            ->fine(__('identity::mail.verify.ignore'))
            ->footer(__('identity::mail.verify.why', ['email' => MailText::ltr((string) $notifiable->email)]),
                [__('mail.help') => MailLinks::help(), __('mail.privacy') => MailLinks::privacy()]);
    }
}
