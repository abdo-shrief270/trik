<?php

declare(strict_types=1);

namespace Modules\Developer\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A webhook was switched off after failing for days (#285), to the workspace's owners, in Arabic and English. Queued,
 * after commit. The workspace name is typed by users and the address is the receiver's: plain words, never a link.
 */
final class WebhookDisabledNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(public readonly string $workspace, public readonly string $address, public readonly int $failures, public readonly string $url)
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
        $ws = self::plain($this->workspace);
        $address = self::plain($this->address);

        return (new MailMessage)->greeting('أهلاً،')
            ->subject("{$ws} · وقفنا Webhook بيفشل / A failing webhook was switched off")
            ->line("الـ webhook اللي بيبعت لـ {$address} فشل {$this->failures} مرة ورا بعض لأكتر من 3 أيام، فوقفناه. صلّح العنوان أو السيرفر وشغّله تاني من الإعدادات، وتقدر تعيد إرسال الأحداث من سجل الإرسال.")
            ->action('إعدادات المطورين · Developer settings', $this->url)
            ->line('---')
            ->line("The webhook sending to {$address} failed {$this->failures} times in a row for more than 3 days, so we switched it off. Fix the address or the server, switch it back on in Settings, and replay the events you missed from its delivery log.");
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}\s._\/-]+/u', ' ', mb_substr($text, 0, 120)));
    }
}
