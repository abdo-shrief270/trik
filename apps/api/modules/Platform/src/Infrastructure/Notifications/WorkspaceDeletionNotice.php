<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Workspace deletion (#427), by email from the queue after the change commits.
 *
 * - To the workspace's owners: `scheduled` (when, and how to stop it), `cancelled`, `deleted`.
 * - To Trik's owner staff (ADR 0013 §8 alerts): `requested` (waiting for your approval), `scheduled`, `cancelled`, `deleted`.
 *
 * Never names customers or content: the workspace name, dates and the staff reason only.
 */
final class WorkspaceDeletionNotice extends Notification implements ShouldQueue
{
    use Queueable;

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
        $mail = (new MailMessage)->greeting('Hello,');
        $name = $this->workspaceName;

        return match ($this->kind) {
            'scheduled' => $mail
                ->subject("Your Trik workspace \"{$name}\" will be deleted")
                ->line("Trik will delete the workspace \"{$name}\" and everything in it on {$this->when()} (UTC): conversations, orders, contacts, connected numbers and stores.")
                ->line('Until then the workspace is paused: nothing is sent from it.')
                ->line('If this is a mistake, reply on WhatsApp to Trik support before then and we will stop it.'),
            'cancelled' => $mail
                ->subject("The deletion of \"{$name}\" was cancelled")
                ->line("Trik will not delete the workspace \"{$name}\".")
                ->line('If it was paused for the deletion, it works again now.'),
            default => $mail
                ->subject("Your Trik workspace \"{$name}\" was deleted")
                ->line("The workspace \"{$name}\" and its data were deleted from Trik's systems.")
                ->line('Encrypted backups age out within about 5 weeks, as our privacy policy says. Your Trik account itself stays.'),
        };
    }

    private function forStaff(): MailMessage
    {
        $mail = (new MailMessage)->greeting('Trik HQ');
        $name = $this->workspaceName;
        $by = $this->actor !== null ? " by {$this->actor}" : '';

        return match ($this->kind) {
            'requested' => $mail
                ->subject("[Trik HQ] Deleting \"{$name}\" needs your approval")
                ->line("Deleting the workspace \"{$name}\" was requested{$by}: \"{$this->reason}\".")
                ->line('Approve or cancel it in Trik HQ → Deletions.'),
            'scheduled' => $mail
                ->subject("[Trik HQ] \"{$name}\" will be deleted on {$this->when()}")
                ->line("Approved{$by}. The workspace is suspended and will be deleted on {$this->when()} (UTC) unless cancelled."),
            'cancelled' => $mail
                ->subject("[Trik HQ] Deleting \"{$name}\" was cancelled")
                ->line("Cancelled{$by}: \"{$this->reason}\"."),
            default => $mail
                ->subject("[Trik HQ] \"{$name}\" was deleted")
                ->line("The workspace \"{$name}\" was deleted."),
        };
    }

    private function when(): string
    {
        return $this->runAfter !== null ? Carbon::parse($this->runAfter)->utc()->format('Y-m-d H:i') : '';
    }
}
