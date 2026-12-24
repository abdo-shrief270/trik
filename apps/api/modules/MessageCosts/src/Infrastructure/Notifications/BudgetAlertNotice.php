<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\MessageCosts\Application\LocalEstimate;
use Modules\MessageCosts\Domain\BudgetLevels;
use Modules\Workspaces\Application\MailMoney;

/**
 * A message budget alert (#136) to the workspace's owners and admins (E10), in the person's language, from the queue. Amounts
 * in USD (what Meta bills) with the pounds estimate. The workspace name is reduced to plain words.
 */
final class BudgetAlertNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    // Plain properties with defaults, so a notice queued by the previous release still reads.

    /** @var array<string, int> category => micros spent this month */
    public array $byCategory = [];

    public ?bool $hardStop = null;

    /** The month the budget is for (its first day) and the days left in it, in the workspace's time zone. */
    public string $month = '';

    public ?int $daysLeft = null;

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
        $ws = MailText::plain($this->workspace);
        $percent = BudgetLevels::percent($this->spentMicros, $this->limitMicros);
        $total = $this->scope === 'total';
        $scope = in_array($this->scope, ['total', 'marketing', 'utility', 'authentication'], true) ? $this->scope : 'service';
        $t = 'message_costs::mail.';
        $with = [
            'workspace' => $ws, 'percent' => $percent, 'budget' => __("{$t}scopes.{$scope}"), 'spent' => MailMoney::usd($this->spentMicros), 'limit' => MailMoney::usd($this->limitMicros),
            'egp' => MailMoney::of(LocalEstimate::egp($this->spentMicros)['amount_minor'], 'EGP'),
        ];
        $full = $this->level >= 100 ? 'full' : 'part';
        $left = $this->daysLeft === null ? '' : ' '.trans_choice($t.'left', $this->daysLeft, ['count' => $this->daysLeft]);
        $rows = [];
        if ($total && $this->byCategory !== []) {
            foreach (['marketing', 'utility', 'authentication', 'service'] as $category) {
                if (($this->byCategory[$category] ?? 0) > 0) {
                    $rows[] = ['label' => __("{$t}categories.{$category}"), 'value' => MailMoney::usd($this->byCategory[$category])];
                }
            }
            $rows[] = ['label' => __($t.'total'), 'value' => $with['spent'], 'total' => true];
        }

        $mail = (new TrikMail(__("{$t}title.{$full}", $with), $ws))
            ->subject(__("{$t}subject.{$full}", $with))
            ->hello($this->recipientName)
            ->say(__($t.'line', [...$with, 'month' => $this->month !== '' ? MailText::monthName($this->month) : __($t.'this_month')]).$left)
            ->meter($percent, __($t.'spent', $with), __($t.'of', $with))
            ->rows($rows);
        // the hard stop follows the whole budget only, never one type's cap
        if ($total && $this->hardStop === true) {
            $mail->note($this->level >= 100 ? 'bad' : 'warn', __("{$t}stop.{$full}"));
        }

        return $mail->button(__($t.'action'), $this->url)
            ->fine(__($t.'estimate'))
            ->footer(__($t.'why', $with), [__($t.'settings') => MailLinks::app('/settings/message-costs'), __('mail.help') => MailLinks::help('costs-and-budget')]);
    }
}
