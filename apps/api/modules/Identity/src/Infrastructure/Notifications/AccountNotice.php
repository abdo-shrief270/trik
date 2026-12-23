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
use Modules\Identity\Infrastructure\Models\User;

/**
 * Tells a user that something changed on their account: by Trik support (#424: two-step sign-in reset, email changed,
 * sent to the old address too) or by themselves (S1, S2: password changed, email change asked for or done, sent to the
 * old address). From the queue, after the change commits; it never fails the action.
 */
final class AccountNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** When it happened. A plain property, so a notice queued by the previous release still reads. */
    public string $at = '';

    /** @param 'two_factor_reset'|'email_changed'|'password_changed'|'email_change_requested'|'email_changed_self'|'email_in_use' $kind */
    public function __construct(public readonly string $kind, public readonly ?string $newEmail = null)
    {
        $this->at = now()->toIso8601String();
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** E12, in the person's language (#89): Laravel switches to it while sending (User::preferredLocale()). */
    public function toMail(object $notifiable): MailMessage
    {
        $text = 'identity::mail.notice.'.$this->kind.'.';
        $email = MailText::ltr((string) $this->newEmail);
        $mail = (new TrikMail(__($text.'title')))
            ->subject(__($text.'subject'))
            // email_in_use goes to a stranger's address: never say who asked
            ->hello($notifiable instanceof User ? (string) $notifiable->name : $this->recipientName)
            ->say(__($text.'line', ['email' => $email]))
            ->rows([
                $this->at !== '' ? ['label' => __('identity::mail.notice.when'), 'value' => MailText::moment($this->at, 'Africa/Cairo')] : null,
                $this->newEmail !== null ? ['label' => __('identity::mail.notice.new_email'), 'value' => $email] : null,
            ]);

        if ($this->kind === 'email_in_use') {
            $mail->say(__($text.'next'));
        } else {
            $mail->say(__('identity::mail.notice.you'))->note('bad', __($text.'not_you'));
        }
        // whoever reads a mail sent to the old address can't sign in with it any more: they get support, not a button
        if (in_array($this->kind, ['password_changed', 'email_change_requested', 'two_factor_reset'], true)) {
            $mail->button(__($text.'action'), MailLinks::app('/settings/security'));
        }

        return $mail->fine(__('identity::mail.notice.never_asks'))
            ->footer(__($this->kind === 'email_in_use' ? $text.'why' : 'identity::mail.notice.why'),
                [__('identity::mail.notice.settings') => MailLinks::app('/settings/security'), __('mail.help') => MailLinks::help()]);
    }
}
