<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A number health alert (#54) to the workspace's owners, in Arabic and English. From the queue, after the change
 * commits. Names typed by people (workspace, number label) are reduced to plain words, never a link.
 */
final class NumberAlertNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $kind,
        public readonly string $workspace,
        public readonly string $number,
        public readonly string $url,
        public readonly array $data = [],
    ) {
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
        $n = self::plain($this->number);
        $d = $this->data;
        $mail = (new MailMessage)->greeting('أهلاً،');
        $used = is_numeric($d['used'] ?? null) ? number_format((int) $d['used']) : '?';
        $limit = is_numeric($d['limit'] ?? null) ? number_format((int) $d['limit']) : '?';

        $mail = match ($this->kind) {
            'tier_limit_near' => $mail->subject("{$ws} · رقم {$n} قرب من حد الرسايل / {$n} is close to its WhatsApp limit")
                ->line("رقم {$n} بعت لـ {$used} عميل في آخر 24 ساعة من حده {$limit}. لما يوصل للحد واتساب هيوقف الرسايل الجديدة لحد ما اليوم يعدي.")
                ->line('---')
                ->line("{$n} has reached {$used} of its {$limit} customers in the last 24 hours. At the limit WhatsApp stops new conversations until the window rolls over."),
            'quality_dropped' => $mail->subject("{$ws} · جودة رقم {$n} نزلت / {$n}'s WhatsApp quality dropped")
                ->line("تقييم جودة رقم {$n} عند واتساب نزل. قلل الرسايل التسويقية وابعت بس للعملاء اللي وافقوا، علشان الرقم ما يتقيدش.")
                ->line('---')
                ->line("WhatsApp lowered {$n}'s quality rating. Send fewer marketing messages and only to customers who opted in, so the number isn't limited."),
            'number_restricted', 'number_flagged' => $mail->subject("{$ws} · واتساب قيّد رقم {$n} / WhatsApp restricted {$n}")
                ->line("واتساب حط قيد أو تحذير على رقم {$n}. افتح صفحة صحة الرقم في Trik علشان تعرف التفاصيل.")
                ->line('---')
                ->line("WhatsApp put a restriction or warning on {$n}. Open the number's health page in Trik for the details."),
            default => $mail->subject("{$ws} · اسم رقم {$n} اترفض / {$n}'s display name was declined")
                ->line("واتساب رفض اسم العرض لرقم {$n}. اختار اسم يطابق اسم نشاطك وابعته تاني.")
                ->line('---')
                ->line("WhatsApp declined {$n}'s display name. Choose a name that matches your business and submit it again."),
        };

        return $mail->action('صحة الرقم · Number health', $this->url);
    }

    /** Letters, digits, spaces and plain punctuation only: no Markdown, HTML or URLs. */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{N}\p{M} .,+\-&\'’]/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = (string) preg_replace('/(\p{L}|\p{N})\.(\p{L})/u', '$1 . $2', $text);

        return trim(mb_substr($text, 0, 80));
    }
}
