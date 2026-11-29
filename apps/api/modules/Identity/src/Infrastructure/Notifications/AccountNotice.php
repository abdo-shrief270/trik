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

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting('Hello,');

        return match ($this->kind) {
            'two_factor_reset' => $mail
                ->subject('Two-step sign-in was turned off on your Trik account')
                ->line('At your request, Trik support turned off two-step sign-in on your account and signed you out everywhere.')
                ->line('Turn it back on in Settings → Account as soon as you sign in.')
                ->line('If you did not ask for this, reply on WhatsApp to Trik support right away.'),
            default => $mail
                ->subject('The email on your Trik account was changed')
                ->line('At your request, Trik support changed the email on your account to '.$this->newEmail.'.')
                ->line('If you did not ask for this, reply on WhatsApp to Trik support right away.'),
        };
    }
}
