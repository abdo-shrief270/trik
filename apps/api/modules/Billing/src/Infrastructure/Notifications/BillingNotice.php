<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Billing emails to a workspace's owners (and the organization's billing contact for money matters), in Arabic and
 * English: the trial is ending or ended (#150), a payment failed or went through (#149), an invoice is due, the data
 * export is ready (#153), a renewal kept the plan because the chosen one isn't sold in the billing currency (#147). From the queue, after the change commits. The workspace name is typed by users: reduced to
 * plain words, never a link.
 */
final class BillingNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /**
     * @param  'trial_ending'|'trial_ended'|'payment_failed'|'payment_received'|'invoice_due'|'export_ready'|'plan_change_kept'  $kind
     * @param  array<string, string|int>  $data
     */
    public function __construct(public readonly string $kind, public readonly string $workspace, public readonly string $url, public readonly array $data = [])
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
        $d = $this->data;
        $mail = (new MailMessage)->greeting('أهلاً،');

        return match ($this->kind) {
            'trial_ending' => $mail->subject("{$ws} · التجربة بتخلص خلال {$d['days']} يوم / Your Trik trial ends in {$d['days']} days")
                ->line("التجربة المجانية لـ {$ws} بتخلص خلال {$d['days']} يوم. اختار باقة علشان كل حاجة تفضل شغالة.")
                ->action('اختار باقة · Choose a plan', $this->url)
                ->line('---')
                ->line("The free trial of {$ws} ends in {$d['days']} days. Choose a plan to keep everything running.")
                ->line('بعد التجربة الطلبات هتفضل تتأكد، بس الحملات الجديدة هتقف لحد ما تختار باقة. · After the trial, orders keep being confirmed; new campaigns wait until you choose a plan.'),
            'trial_ended' => $mail->subject("{$ws} · التجربة خلصت / Your Trik trial has ended")
                ->line("التجربة المجانية لـ {$ws} خلصت. الطلبات لسه بتتأكد، بس الحملات الجديدة واقفة لحد ما تختار باقة.")
                ->action('اختار باقة · Choose a plan', $this->url)
                ->line('---')
                ->line("The free trial of {$ws} has ended. Orders are still confirmed, but new campaigns wait until you choose a plan."),
            'payment_failed' => $mail->subject("{$ws} · الدفع ما تمش / A Trik payment failed")
                ->line("ما قدرناش نحصّل الفاتورة {$d['number']} ({$d['amount']}). هنحاول تاني، وتقدر تدفع دلوقتي من الإعدادات.")
                ->action('ادفع الفاتورة · Pay the invoice', $this->url)
                ->line('---')
                ->line("We could not collect invoice {$d['number']} ({$d['amount']}). We will try again; you can pay now from Settings.")
                ->line("لو ما اتدفعتش لحد {$d['grace_ends']} الحملات الجديدة هتقف. · If it is still unpaid on {$d['grace_ends']}, new campaigns are paused."),
            'invoice_due' => $mail->subject("{$ws} · فاتورة جديدة {$d['number']} / New Trik invoice {$d['number']}")
                ->line("الفاتورة {$d['number']} بمبلغ {$d['amount']} مستحقة. ادفعها من الإعدادات.")
                ->action('ادفع الفاتورة · Pay the invoice', $this->url)
                ->line('---')
                ->line("Invoice {$d['number']} for {$d['amount']} is due. Pay it from Settings."),
            'payment_received' => $mail->subject("{$ws} · استلمنا الدفع / Payment received")
                ->line("استلمنا {$d['amount']} للفاتورة {$d['number']}. شكراً!")
                ->action('الفواتير · Invoices', $this->url)
                ->line('---')
                ->line("We received {$d['amount']} for invoice {$d['number']}. Thank you!"),
            'plan_change_kept' => $mail->subject("{$ws} · اشتراكك اتجدد على نفس الباقة / Your Trik plan renewed unchanged")
                ->line("الباقة اللي اخترتها للفترة الجاية ({$d['plan']}) مش متاحة بعملة الفوترة {$d['currency']}، فالاشتراك اتجدد على {$d['kept']}. تقدر تختار باقة تانية من الإعدادات.")
                ->action('الباقات · Plans', $this->url)
                ->line('---')
                ->line("The plan you chose for the next term ({$d['plan']}) is not sold in your billing currency, {$d['currency']}, so your subscription renewed on {$d['kept']}. You can choose another plan from Settings."),
            default => $mail->subject("{$ws} · نسخة البيانات جاهزة / Your Trik data export is ready")
                ->line("نسخة كل بيانات {$ws} جاهزة للتحميل لحد {$d['expires']}.")
                ->action('حمّل البيانات · Download', $this->url)
                ->line('---')
                ->line("The export of all of {$ws}'s data is ready to download until {$d['expires']}. Sign in to download it."),
        };
    }

    /** Letters, digits, spaces and plain punctuation only: no Markdown, HTML or URLs. */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{N}\p{M} .,\-&\'’]/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = (string) preg_replace('/(\p{L}|\p{N})\.(\p{L})/u', '$1 . $2', $text);

        return trim(mb_substr($text, 0, 80));
    }
}
