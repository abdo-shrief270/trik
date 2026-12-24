<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Analytics\Application\Digest;
use Modules\MessageCosts\Application\LocalEstimate;
use Modules\Workspaces\Application\MailMoney;
use Symfony\Component\Mime\Email;

/**
 * The daily or weekly digest (#226, E7), in the person's language, from the queue. Numbers in Western digits. The unsubscribe link opens
 * the web app's page (which confirms with a POST, so link scanners can't unsubscribe anyone); the one-click header
 * (RFC 8058) posts to the API directly.
 */
final class DailyDigestNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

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
        $ws = MailText::plain($this->workspace);
        $n = $this->numbers;
        $part = fn (string $key): array => is_array($n[$key] ?? null) ? $n[$key] : [];
        ['orders' => $o, 'conversations' => $c, 'now' => $now, 'message_costs' => $costs, 'revenue' => $revenue] = [
            'orders' => $part('orders'), 'conversations' => $part('conversations'), 'now' => $part('now'), 'message_costs' => $part('message_costs'), 'revenue' => $part('revenue'),
        ];
        $int = fn (mixed $v): int => is_numeric($v) ? (int) $v : 0;
        $currency = is_string($n['currency'] ?? null) ? $n['currency'] : 'EGP';
        $cost = $int($costs['cost_micros'] ?? 0);
        $day = is_string($n['day'] ?? null) ? $n['day'] : '';
        $from = is_string($n['from'] ?? null) ? $n['from'] : $day;
        $rate = is_numeric($n['confirmation_rate'] ?? null) ? ' · '.round((float) $n['confirmation_rate'] * 100).'%' : '';
        $waiting = $int($o['open'] ?? 0);
        $overdue = $int($now['overdue_conversations'] ?? 0);
        $t = 'analytics::mail.digest.';
        $kind = $this->weekly ? 'weekly' : 'daily';
        $with = ['workspace' => $ws, 'day' => MailText::dayMonth($day), 'weekday' => MailText::weekday($day), 'range' => MailText::range($from, $day),
            'email' => MailText::ltr($this->address($notifiable)), 'time' => sprintf('%02d:00', Digest::hour())];
        $unsubscribe = MailLinks::app('/unsubscribe?'.$this->unsubscribeQuery);
        $oneClick = rtrim((string) config('app.url'), '/').'/v1/analytics/digest/unsubscribe?'.$this->unsubscribeQuery;

        $mail = (new TrikMail(__($t.$kind.'.title', $with), $ws))
            ->subject(__($t.$kind.'.subject', $with))
            ->say(__($t.$kind.'.line', $with))
            ->rows([
                ['section' => __($t.'orders')],
                ['label' => __($t.'new'), 'value' => number_format($int($o['placed'] ?? 0))],
                ['label' => __($t.'confirmed'), 'value' => number_format($int($o['confirmed'] ?? 0)).$rate],
                ['label' => __($t.'cancelled'), 'value' => number_format($int($o['cancelled'] ?? 0))],
                isset($o['open']) ? ['label' => __($t.'waiting'), 'value' => number_format($waiting)] : null,
                ['section' => __($t.'conversations')],
                ['label' => __($t.'new'), 'value' => number_format($int($c['started'] ?? 0))],
                ['label' => __($t.'unread'), 'value' => number_format($int($now['unread_conversations'] ?? 0))],
                ['label' => __($t.'overdue'), 'value' => number_format($overdue)],
                ['section' => __($t.'money')],
                ['label' => __($t.'revenue'), 'value' => MailMoney::of($int($revenue['confirmed_minor'] ?? 0), $currency)],
                ['label' => __($t.'costs'), 'value' => MailMoney::usd($cost).' · '.__('analytics::mail.about', ['amount' => MailMoney::of(LocalEstimate::egp($cost)['amount_minor'], 'EGP')])],
            ]);
        $todo = array_values(array_filter([
            $waiting > 0 ? trans_choice($t.'todo_orders', $waiting, ['count' => number_format($waiting)]) : null,
            $overdue > 0 ? trans_choice($t.'todo_overdue', $overdue, ['count' => number_format($overdue)]) : null,
        ]));
        if ($todo !== []) {
            $mail->note('info', __($t.'todo', ['what' => implode(__($t.'and'), $todo)]));
        }

        return $mail->button(__($t.'action'), $this->url)
            ->fine(__($t.'estimate'))
            ->footer(__($t.$kind.'.why', $with), [
                __($t.$kind.'.stop') => $unsubscribe,
                __('analytics::mail.settings') => MailLinks::app('/settings/report-emails'),
                __('mail.help') => MailLinks::help(),
            ])
            ->withSymfonyMessage(function (Email $message) use ($oneClick): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$oneClick.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }
}
