<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a user that Trik support changed something on their account (#424): two-step sign-in reset, email changed
 * (sent to the old address too). From the queue, after the change commits; it never fails the action.
 */
final class AccountNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** @param 'two_factor_reset'|'email_changed' $kind */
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
            default => $mail
                ->subject(__('identity::mail.notice.email_changed.subject'))
                ->line(__('identity::mail.notice.email_changed.line', ['email' => (string) $this->newEmail]))
                ->line(__('identity::mail.notice.not_you')),
        };
    }
}
