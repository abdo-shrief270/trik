<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Workspace deletion (#427, E16 and the staff copies of E15), each in the person's language, by email from the queue after the change commits.
 *
 * - To the workspace's owners: `scheduled` (when, and how to stop it), `cancelled`, `deleted`.
 * - To Trik's owner staff (ADR 0013 §8 alerts): `requested` (waiting for your approval), `scheduled`, `cancelled`, `deleted`.
 *
 * Never names customers or content: the workspace name, dates and the staff reason only.
 */
final class WorkspaceDeletionNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /**
     * @param  'requested'|'scheduled'|'cancelled'|'deleted'  $kind
     * @param  bool  $staff  the copy for Trik's owner staff, not the seller
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $workspaceName,
        public readonly bool $staff = false,
        public readonly ?string $runAfter = null,
        public readonly ?string $reason = null,
        public readonly ?string $actor = null,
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
        return $this->staff ? $this->forStaff() : $this->forSeller();
    }

    private function forSeller(): MailMessage
    {
        $name = MailText::plain($this->workspaceName);
        $kind = in_array($this->kind, ['scheduled', 'cancelled'], true) ? $this->kind : 'deleted';
        $t = "platform::mail.deletion.{$kind}.";
        $date = $this->runAfter !== null ? MailText::dayMonth($this->runAfter) : '';
        $with = ['workspace' => $name, 'date' => $date, 'when' => $this->when()];

        $mail = (new TrikMail(__($t.'title', $with), $name))
            ->subject(__($t.'subject', $with))
            ->hello($this->recipientName)
            ->say(__($t.'line', $with));
        if ($kind === 'scheduled') {
            $mail->rows([
                ['label' => __($t.'what'), 'value' => __($t.'what_value')],
                ['label' => __($t.'until'), 'value' => __($t.'until_value')],
                ['label' => __($t.'account'), 'value' => __($t.'account_value')],
                ['label' => __($t.'backups'), 'value' => __($t.'backups_value')],
            ])->note('bad', __($t.'mistake', $with))->button(__($t.'action'), MailLinks::app('/support'));
        } elseif ($kind === 'deleted') {
            $mail->rows([
                ['label' => __('platform::mail.deletion.scheduled.account'), 'value' => __('platform::mail.deletion.scheduled.account_value')],
                ['label' => __('platform::mail.deletion.scheduled.backups'), 'value' => __('platform::mail.deletion.scheduled.backups_value')],
            ]);
        } else {
            $mail->button(__($t.'action'), MailLinks::app());
        }

        return $mail->footer(__($kind === 'deleted' ? 'platform::mail.deletion.why_was' : 'platform::mail.deletion.why', $with),
            [__('platform::mail.deletion.privacy') => MailLinks::privacy(), __('mail.help') => MailLinks::help()]);
    }

    private function forStaff(): MailMessage
    {
        $name = MailText::plain($this->workspaceName);
        $kind = in_array($this->kind, ['requested', 'scheduled', 'cancelled'], true) ? $this->kind : 'deleted';
        $t = 'platform::mail.staff_deletion.';
        $with = ['workspace' => $name, 'when' => $this->when()];

        return TrikMail::forStaff(__("{$t}{$kind}.title", $with))
            ->subject('[Trik HQ] '.__("{$t}{$kind}.subject", $with))
            ->say(__("{$t}{$kind}.line", $with))
            ->rows([
                ['label' => __($t.'workspace'), 'value' => $name],
                $this->actor !== null ? ['label' => __("{$t}{$kind}.by"), 'value' => MailText::ltr(MailText::line($this->actor))] : null,
                $this->reason !== null && $kind !== 'deleted' ? ['label' => __($t.'reason'), 'value' => MailText::line($this->reason, 500)] : null,
                $kind === 'scheduled' ? ['label' => __($t.'when'), 'value' => $this->when()] : null,
            ])
            ->button(__($t.'action'), MailLinks::hq('/deletions'))
            ->footer(__('platform::mail.staff_why'), [__('platform::mail.hq') => MailLinks::hq()]);
    }

    private function when(): string
    {
        return $this->runAfter !== null ? MailText::moment($this->runAfter) : '';
    }
}
