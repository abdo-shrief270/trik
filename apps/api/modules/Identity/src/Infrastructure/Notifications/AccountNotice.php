<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a user that something changed on their account: by Trik support (#424: two-step sign-in reset, email changed,
 * sent to the old address too) or by themselves (S1, S2: password changed, email change asked for or done, sent to the
 * old address). From the queue, after the change commits; it never fails the action.
 */
final class AccountNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** @param 'two_factor_reset'|'email_changed'|'password_changed'|'email_change_requested'|'email_changed_self'|'email_in_use' $kind */
    public function __construct(public readonly string $kind, public readonly ?string $newEmail = null)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** In the person's language (#89): Laravel switches to it while sending (User::preferredLocale()). */
    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting(__('identity::mail.hello'));

        return match ($this->kind) {
            'two_factor_reset' => $mail
                ->subject(__('identity::mail.notice.two_factor_reset.subject'))
                ->line(__('identity::mail.notice.two_factor_reset.line'))
                ->line(__('identity::mail.notice.two_factor_reset.next'))
                ->line(__('identity::mail.notice.not_you')),
            'password_changed' => $mail
                ->subject(__('identity::mail.notice.password_changed.subject'))
                ->line(__('identity::mail.notice.password_changed.line'))
                ->line(__('identity::mail.notice.not_you')),
            'email_change_requested' => $mail
                ->subject(__('identity::mail.notice.email_change_requested.subject'))
                ->line(__('identity::mail.notice.email_change_requested.line', ['email' => (string) $this->newEmail]))
                ->line(__('identity::mail.notice.email_change_requested.next'))
                ->line(__('identity::mail.notice.not_you')),
            // to an address that already has an account, when someone asked to use it on theirs (never who)
            'email_in_use' => $mail
                ->subject(__('identity::mail.notice.email_in_use.subject'))
                ->line(__('identity::mail.notice.email_in_use.line'))
                ->line(__('identity::mail.notice.email_in_use.next')),
            'email_changed_self' => $mail
                ->subject(__('identity::mail.notice.email_changed.subject'))
                ->line(__('identity::mail.notice.email_changed_self.line', ['email' => (string) $this->newEmail]))
                ->line(__('identity::mail.notice.not_you')),
            default => $mail
                ->subject(__('identity::mail.notice.email_changed.subject'))
                ->line(__('identity::mail.notice.email_changed.line', ['email' => (string) $this->newEmail]))
                ->line(__('identity::mail.notice.not_you')),
        };
    }
}
