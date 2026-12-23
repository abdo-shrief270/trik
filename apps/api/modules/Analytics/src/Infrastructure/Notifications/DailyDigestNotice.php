<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\MessageCosts\Application\LocalEstimate;
use Symfony\Component\Mime\Email;

/**
 * The daily digest (#226), in Arabic and English, from the queue. Numbers in Western digits. The unsubscribe link opens
 * the web app's page (which confirms with a POST, so link scanners can't unsubscribe anyone); the one-click header
 * (RFC 8058) posts to the API directly.
 */
final class DailyDigestNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** The weekly digest (ui-refresh A12): numbers from `from` to `day`. A plain property, so notices queued before it still read. */
    public bool $weekly = false;

    /** @param array<string, mixed> $numbers */
    public function __construct(
        public readonly string $workspace,
        public readonly array $numbers,
        public readonly string $unsubscribeQuery,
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
        $n = $this->numbers;
        $o = is_array($n['orders'] ?? null) ? $n['orders'] : [];
        $c = is_array($n['conversations'] ?? null) ? $n['conversations'] : [];
        $now = is_array($n['now'] ?? null) ? $n['now'] : [];
        $costs = is_array($n['message_costs'] ?? null) ? $n['message_costs'] : [];
        $revenue = is_array($n['revenue'] ?? null) ? $n['revenue'] : [];
        $int = fn (mixed $v): string => number_format(is_numeric($v) ? (int) $v : 0);
        $rate = is_numeric($n['confirmation_rate'] ?? null) ? round((float) $n['confirmation_rate'] * 100).'%' : '—';
        $currency = is_string($n['currency'] ?? null) ? $n['currency'] : '';
        $money = fn (mixed $minor): string => number_format((is_numeric($minor) ? (int) $minor : 0) / 100, 2).' '.$currency;
        $cost = is_numeric($costs['cost_micros'] ?? null) ? (int) $costs['cost_micros'] : 0;
        $usd = '$'.number_format($cost / 1_000_000, 2);
        $egp = number_format(LocalEstimate::egp($cost)['amount_minor'] / 100, 2);
        $day = is_string($n['day'] ?? null) ? $n['day'] : '';
        $from = is_string($n['from'] ?? null) ? $n['from'] : $day;
        $unsubscribe = rtrim((string) config('app.frontend_url'), '/').'/unsubscribe?'.$this->unsubscribeQuery;
        $oneClick = rtrim((string) config('app.url'), '/').'/v1/analytics/digest/unsubscribe?'.$this->unsubscribeQuery;

        return (new MailMessage)
            ->subject($this->weekly ? "{$ws} · ملخص الأسبوع {$from} – {$day} / Weekly summary {$from} – {$day}" : "{$ws} · ملخص يوم {$day} / Daily summary {$day}")
            ->greeting('صباح الخير،')
            ->line("الطلبات: {$int($o['placed'] ?? 0)} جديدة، {$int($o['confirmed'] ?? 0)} اتأكدت، {$int($o['cancelled'] ?? 0)} اتلغت (نسبة التأكيد {$rate}).")
            ->line("المحادثات: {$int($c['started'] ?? 0)} جديدة؛ دلوقتي {$int($now['unread_conversations'] ?? 0)} مش مقروءة و{$int($now['overdue_conversations'] ?? 0)} متأخرة.")
            ->line("الإيراد المؤكد: {$money($revenue['confirmed_minor'] ?? 0)}. تكلفة الرسايل: {$usd} (حوالي {$egp} ج.م، تقدير).")
            ->line('---')
            ->line("Orders: {$int($o['placed'] ?? 0)} new, {$int($o['confirmed'] ?? 0)} confirmed, {$int($o['cancelled'] ?? 0)} cancelled (confirmation rate {$rate}).")
            ->line("Conversations: {$int($c['started'] ?? 0)} new; now {$int($now['unread_conversations'] ?? 0)} unread and {$int($now['overdue_conversations'] ?? 0)} overdue.")
            ->line("Confirmed revenue: {$money($revenue['confirmed_minor'] ?? 0)}. Message costs: {$usd} (about EGP {$egp}, an estimate).")
            ->action('التقارير · Reports', $this->url)
            ->line($this->weekly ? "لإيقاف الملخص الأسبوعي / To stop the weekly summary: {$unsubscribe}" : "لإيقاف الملخص اليومي / To stop the daily summary: {$unsubscribe}")
            ->withSymfonyMessage(function (Email $message) use ($oneClick): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$oneClick.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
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
