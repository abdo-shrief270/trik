<?php

declare(strict_types=1);

namespace Modules\Workspaces\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * The team invitation (E3), in the invited person's language, or the workspace's when they have no account yet. Sent
 * from the queue after the invitation commits. The workspace, inviter and custom role names are typed by users: they are
 * reduced to plain words, so a name never turns into a link in a mail sent from trik.chat.
 */
final class WorkspaceInvitationMail extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** Plain properties with defaults, so an invitation queued by the previous release still reads. */
    public string $role = '';

    public string $customRole = '';

    public string $timezone = 'Africa/Cairo';

    public function __construct(
        public readonly string $workspace,
        public readonly string $inviter,
        public readonly string $url,
        public readonly Carbon $expiresAt,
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
        $workspace = MailText::plain($this->workspace);
        $inviter = MailText::plain($this->inviter);
        $email = MailText::ltr($this->address($notifiable));
        $role = $this->customRole !== '' ? MailText::plain($this->customRole) : ($this->role !== '' ? (string) __('workspaces::mail.roles.'.$this->role) : '');
        $by = $inviter !== '' ? 'by' : 'nobody';

        return (new TrikMail(__("workspaces::mail.invitation.title.{$by}", ['inviter' => $inviter, 'workspace' => $workspace]), $workspace))
            ->subject(__('workspaces::mail.invitation.subject', ['workspace' => $workspace]))
            ->hello($this->recipientName)
            ->say(__("workspaces::mail.invitation.line.{$by}", ['inviter' => $inviter, 'workspace' => $workspace]))
            ->rows([
                $email !== '' ? ['label' => __('workspaces::mail.invitation.for'), 'value' => $email] : null,
                $role !== '' ? ['label' => __('workspaces::mail.invitation.role'), 'value' => $role] : null,
                ['label' => __('workspaces::mail.invitation.until'), 'value' => __('workspaces::mail.invitation.once', ['date' => MailText::day($this->expiresAt, $this->timezone)])],
            ])
            ->button(__('workspaces::mail.invitation.action'), $this->url)
            ->fine(__('workspaces::mail.invitation.ignore'))
            ->footer(__("workspaces::mail.invitation.why.{$by}", ['inviter' => $inviter, 'workspace' => $workspace]),
                [__('mail.help') => MailLinks::help(), __('mail.privacy') => MailLinks::privacy()]);
    }
}
