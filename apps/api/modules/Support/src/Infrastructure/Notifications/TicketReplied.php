<?php

declare(strict_types=1);

namespace Modules\Support\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Trik support answered a seller's request (D1). From the queue, after the reply commits. No text: a link to read it. */
final class TicketReplied extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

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
        $url = rtrim((string) config('app.frontend_url'), '/')."/support/{$this->ticketId}";

        return (new MailMessage)
            ->subject(__('support::mail.replied.subject', ['number' => $this->number]))
            ->greeting(__('support::mail.replied.hello'))
            ->line(__('support::mail.replied.line', ['subject' => $this->subject]))
            ->action(__('support::mail.replied.action'), $url)
            ->line(__('support::mail.replied.answer'));
    }
}
