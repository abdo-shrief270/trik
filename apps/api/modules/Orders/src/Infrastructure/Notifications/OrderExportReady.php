<?php

declare(strict_types=1);

namespace Modules\Orders\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Your orders export is ready" (W5), in Arabic and English, to the team member who asked. The link opens the orders
 * page, where they download it signed in: never a bearer link in an email. Queued, after commit.
 */
final class OrderExportReady extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public readonly string $workspace, public readonly string $url, public readonly string $expires, public readonly int $rows)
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
        // the workspace name is typed by users: plain words only, never a link
        $ws = trim((string) preg_replace('/[^\p{L}\p{N} _.\-]+/u', ' ', $this->workspace));

        return (new MailMessage)->greeting('أهلاً،')
            ->subject("{$ws} · ملف الطلبات جاهز / Your orders export is ready")
            ->line("ملف الطلبات ({$this->rows}) لـ {$ws} جاهز للتحميل لحد {$this->expires}.")
            ->action('حمّل الملف · Download', $this->url)
            ->line('---')
            ->line("The export of {$ws}'s orders ({$this->rows}) is ready to download until {$this->expires}. Sign in to download it.");
    }
}
