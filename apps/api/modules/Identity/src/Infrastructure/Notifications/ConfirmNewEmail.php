<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Notifications;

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
        return (new MailMessage)
            ->subject(__('identity::mail.change_email.subject'))
            ->greeting(__('identity::mail.hello'))
            ->line(__('identity::mail.change_email.line'))
            ->action(__('identity::mail.change_email.action'), $this->url)
            ->line(__('identity::mail.change_email.expires', ['count' => $this->minutes]))
            ->line(__('identity::mail.change_email.ignore'));
    }
}
