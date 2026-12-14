<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/** Sent from the queue, so a mail outage never fails or slows the request (see QueuedVerifyEmail). */
final class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(string $token)
    {
        parent::__construct($token);
        $this->afterCommit();
    }

    /** In the person's language (#89): Laravel switches to it while sending (User::preferredLocale()). */
    protected function buildMailMessage($url): MailMessage
    {
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        return (new MailMessage)
            ->subject(__('identity::mail.reset.subject'))
            ->greeting(__('identity::mail.hello'))
            ->line(__('identity::mail.reset.line'))
            ->action(__('identity::mail.reset.action'), $url)
            ->line(__('identity::mail.reset.expires', ['count' => $minutes]))
            ->line(__('identity::mail.reset.ignore'));
    }
}
