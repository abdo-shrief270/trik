<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\MessageCosts\Application\LocalEstimate;

/**
 * A message budget alert (#136) to the workspace's owners and admins, in Arabic and English, from the queue. Amounts
 * in USD (what Meta bills) with the pounds estimate. The workspace name is reduced to plain words.
 */
final class BudgetAlertNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public readonly string $workspace,
        public readonly string $scope,
        public readonly int $level,
        public readonly int $spentMicros,
        public readonly int $limitMicros,
        public readonly string $url,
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
        $spent = self::usd($this->spentMicros);
        $limit = self::usd($this->limitMicros);
        $egp = number_format(LocalEstimate::egp($this->spentMicros)['amount_minor'] / 100, 2);
        [$scopeAr, $scopeEn] = match ($this->scope) {
            'total' => ['ميزانية الرسايل الشهرية', 'monthly message budget'],
            'marketing' => ['حد الرسايل التسويقية', 'marketing messages cap'],
            'utility' => ['حد رسايل الخدمة (utility)', 'utility messages cap'],
            'authentication' => ['حد رسايل التحقق', 'authentication messages cap'],
            default => ['حد رسايل الردود', 'service messages cap'],
        };

        return (new MailMessage)
            ->subject("{$ws} · وصلت {$this->level}% من {$scopeAr} / {$this->level}% of your {$scopeEn}")
            ->greeting('أهلاً،')
            ->line("صرفت {$spent} من {$limit} الشهر ده (حوالي {$egp} ج.م، تقدير). ".($this->level >= 100 ? 'لو مفعّل الإيقاف عند 100%، الحملات التسويقية مش هتبدأ لحد الشهر الجاي أو لحد ما تزود الميزانية.' : ''))
            ->line('---')
            ->line("You have spent {$spent} of {$limit} this month (about EGP {$egp}, an estimate). ".($this->level >= 100 ? 'If the hard stop is on, marketing campaigns won\'t start until next month or until you raise the budget.' : ''))
            ->action('تكلفة الرسايل · Message costs', $this->url);
    }

    /** Letters, digits, spaces and plain punctuation only: no Markdown, HTML or URLs. */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{N}\p{M} .,+\-&\'’]/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = (string) preg_replace('/(\p{L}|\p{N})\.(\p{L})/u', '$1 . $2', $text);

        return trim(mb_substr($text, 0, 80));
    }

    private static function usd(int $micros): string
    {
        return '$'.number_format($micros / 1_000_000, 2);
    }
}
