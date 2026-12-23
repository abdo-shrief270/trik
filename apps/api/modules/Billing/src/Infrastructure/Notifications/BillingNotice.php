<?php

declare(strict_types=1);

namespace Modules\Billing\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Workspaces\Application\MailMoney;

/**
 * Billing emails to a workspace's owners (and the organization's billing contact for money matters), each in the
 * person's language (E4, E5, E6, E13): the trial is ending or ended (#150), a payment failed or went through (#149), an invoice is due, the data
 * export is ready (#153), a renewal kept the plan because the chosen one isn't sold in the billing currency (#147). From the queue, after the change commits. The workspace name is typed by users: reduced to
 * plain words, never a link.
 */
final class BillingNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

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
        $ws = MailText::plain($this->workspace);
        $t = 'billing::mail.'.$this->kind.'.';
        $day = fn (string $key): string => $this->has($key) ? MailText::day((string) $this->data[$key], $this->timezone()) : '';
        $with = [
            'workspace' => $ws, 'number' => MailText::ltr((string) ($this->data['number'] ?? '')), 'amount' => $this->money('amount'),
            'plan' => (string) ($this->data['plan'] ?? ''), 'kept' => (string) ($this->data['kept'] ?? ''), 'currency' => (string) ($this->data['currency'] ?? ''),
            'until' => $this->has('next') ? MailText::day(CarbonImmutable::parse((string) $this->data['next'])->subDay(), $this->timezone()) : '',
            'grace' => $this->has('grace_ends') ? MailText::day((string) $this->data['grace_ends']) : '',
            'date' => $day('ends'), 'weekday' => $this->has('ends') ? MailText::weekday((string) $this->data['ends'], $this->timezone()) : '',
        ];
        $mail = (new TrikMail(__($t.($this->kind === 'trial_ending' && $with['weekday'] !== '' && (int) ($this->data['days'] ?? 7) < 7 ? 'title_on' : 'title'), $with), $ws))->subject(__($t.'subject', $with))->hello($this->recipientName);

        match ($this->kind) {
            'trial_ending' => $this->trialEnding($mail, $with),
            'trial_ended' => $mail->say(__($t.'line', $with))->rows($this->afterTrial(now: true))->button(__('billing::mail.choose_plan'), $this->url),
            'payment_failed' => $mail
                ->say(__($t.($this->has('card') ? 'line_card' : 'line').($with['grace'] !== '' ? '' : '_undated'), [...$with, 'card' => MailText::ltr((string) ($this->data['card'] ?? ''))]))
                ->rows([
                    ['label' => __('billing::mail.invoice'), 'value' => $with['number']],
                    ['label' => __('billing::mail.amount_due'), 'value' => $with['amount']],
                    $this->has('retry') ? ['label' => __($t.'retry'), 'value' => $day('retry')] : null,
                    $with['grace'] !== '' ? ['label' => __('billing::mail.pay_by'), 'value' => $with['grace']] : null,
                ])
                ->note('warn', __($t.($with['grace'] !== '' ? 'after' : 'after_undated'), $with))
                ->button(__('billing::mail.pay'), $this->invoiceUrl())
                ->fine(__($t.'safe')),
            'invoice_due' => $mail
                ->say(__($t.'line', $with))
                ->rows([
                    ['label' => __('billing::mail.invoice'), 'value' => $with['number']],
                    ...$this->lines(),
                    ['label' => __('billing::mail.amount_due'), 'value' => $with['amount'], 'total' => true],
                    $this->has('due') ? ['label' => __('billing::mail.pay_by'), 'value' => $day('due')] : null,
                ])
                ->button(__('billing::mail.pay'), $this->invoiceUrl())
                ->fine(__('billing::mail.print')),
            'payment_received' => $mail
                ->say(__($t.($this->has('next') && $with['plan'] !== '' ? 'line_until' : 'line'), $with))
                ->rows([
                    ['label' => __('billing::mail.invoice'), 'value' => $with['number']],
                    ...$this->lines(),
                    ['label' => __($t.'total'), 'value' => $with['amount'], 'total' => true],
                    $this->has('card') ? ['label' => __($t.'paid_with'), 'value' => __($t.'card', ['card' => MailText::ltr((string) $this->data['card'])])] : null,
                    $this->has('next') && ($this->data['renews'] ?? 1) === 1 ? ['label' => __($t.'next'), 'value' => $day('next')] : null,
                ])
                ->button(__($t.'action'), $this->invoiceUrl())
                ->fine(__('billing::mail.print')),
            'plan_change_kept' => $mail->say(__($t.'line', $with))->button(__($t.'action'), $this->url),
            default => $mail->say(__($t.'line', $with))
                ->rows([$this->has('expires') ? ['label' => __($t.'until'), 'value' => MailText::moment((string) $this->data['expires'], $this->timezone())] : null])
                ->button(__($t.'action'), $this->url)
                ->fine(__($t.'safe')),
        };

        $why = match (true) {
            $this->kind === 'export_ready' => 'billing::mail.why_export',
            in_array($this->kind, ['payment_failed', 'payment_received', 'invoice_due'], true) => 'billing::mail.why_billing',
            default => 'billing::mail.why_owner',
        };

        return $mail->footer(__($why, $with), [__('billing::mail.settings') => MailLinks::app('/settings/billing'), __('mail.help') => MailLinks::help()]);
    }

    /** @param array<string, string> $with */
    private function trialEnding(TrikMail $mail, array $with): void
    {
        $days = (int) ($this->data['days'] ?? 1);
        $left = trans_choice('billing::mail.trial_ending.days', $days, ['count' => $days]);
        $confirmed = (int) ($this->data['confirmed'] ?? 0);
        $dated = $with['date'] !== '';
        $mail->subject(__('billing::mail.trial_ending.subject', [...$with, 'left' => $left]))
            ->say(__('billing::mail.trial_ending.'.($dated ? 'line' : 'line_undated'), [...$with, 'left' => $left]))
            ->rows([
                ...($confirmed > 0 ? [['section' => __('billing::mail.trial_ending.so_far')], ['label' => __('billing::mail.trial_ending.confirmed'), 'value' => number_format($confirmed)]] : []),
                ...$this->afterTrial(now: false),
            ])
            ->button(__('billing::mail.choose_plan'), $this->url)
            ->fine(__('billing::mail.trial_ending.free'));
    }

    /** @return list<array{label: string, value: string}|array{section: string}> */
    private function afterTrial(bool $now): array
    {
        return [
            ['section' => __($now ? 'billing::mail.without_plan_now' : 'billing::mail.without_plan')],
            ['label' => __('billing::mail.orders'), 'value' => __('billing::mail.orders_go_on')],
            ['label' => __('billing::mail.campaigns'), 'value' => __('billing::mail.campaigns_wait')],
        ];
    }

    /**
     * What the invoice is for: only the amounts it has.
     *
     * @return list<array{label: string, value: string}>
     */
    private function lines(): array
    {
        $rows = [];
        foreach (['plan', 'overage', 'proration', 'discount', 'tax', 'credit'] as $line) {
            $minor = (int) ($this->data[$line.'_minor'] ?? 0);
            if ($minor === 0) {
                continue;
            }
            $label = $line === 'plan' ? 'plan_'.(($this->data['interval'] ?? '') === 'year' ? 'year' : 'month') : $line;
            $value = $this->money($line);
            $rows[] = [
                'label' => (string) __("billing::mail.lines.{$label}", ['plan' => (string) ($this->data['plan'] ?? ''), 'rate' => rtrim(rtrim(number_format((int) ($this->data['tax_rate'] ?? 0) / 100, 2), '0'), '.')]),
                'value' => in_array($line, ['discount', 'credit'], true) ? MailText::ltr('-').$value : $value,
            ];
        }

        return $rows;
    }

    /** `<key>_minor` in the invoice's currency; `<key>` as it is in a notice queued by the previous release. */
    private function money(string $key): string
    {
        return isset($this->data[$key.'_minor'], $this->data['currency'])
            ? MailMoney::of((int) $this->data[$key.'_minor'], (string) $this->data['currency'])
            : (string) ($this->data[$key] ?? '');
    }

    private function has(string $key): bool
    {
        return (string) ($this->data[$key] ?? '') !== '';
    }

    private function timezone(): string
    {
        return (string) ($this->data['timezone'] ?? 'UTC');
    }

    private function invoiceUrl(): string
    {
        return $this->url.($this->has('invoice') ? '?'.http_build_query(['invoice' => $this->data['invoice']]) : '');
    }
}
