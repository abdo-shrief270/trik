<?php

declare(strict_types=1);

namespace Modules\Workspaces\Infrastructure\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Workspaces\Domain\FeatureNames;

/**
 * The feature notices (feature flags v2), in Arabic and English: `ready` to the person who asked "tell me when it's
 * ready", once, when the feature turns on for their shop; `upgrade` to the workspace's owners when a teammate asks for
 * a plan that includes a feature. Queued after the change commits. Names typed by users are reduced to plain words.
 */
final class FeatureNoticeMail extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public readonly string $kind,
        public readonly string $feature,
        public readonly string $workspace,
        public readonly string $url,
        public readonly string $asker = '',
        public readonly ?string $plan = null,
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
        $name = FeatureNames::of($this->feature);
        $workspace = WorkspaceInvitationMail::plain($this->workspace);
        $asker = WorkspaceInvitationMail::plain($this->asker);
        $plan = $this->plan !== null ? WorkspaceInvitationMail::plain(ucfirst($this->plan)) : null;

        if ($this->kind === 'ready') {
            return (new MailMessage)
                ->subject("{$name['ar']} شغالة دلوقتي · {$name['en']} is ready")
                ->greeting('أهلاً،')
                ->line("{$name['ar']} اتفتحت لمتجر {$workspace} زي ما طلبت.")
                ->action('افتح تريك · Open Trik', $this->url)
                ->line('---')
                ->line("{$name['en']} is now on for {$workspace}, as you asked.")
                ->line('هنبعتلك الرسالة دي مرة واحدة بس. · We send this notice once.');
        }

        return (new MailMessage)
            ->subject("{$asker} طلب ترقية الباقة · {$asker} asked for an upgrade")
            ->greeting('أهلاً،')
            ->line(($asker !== '' ? $asker : 'حد من فريقك').' عايز يستخدم '.$name['ar'].' في '.$workspace.($plan !== null ? "، وهي موجودة في باقة {$plan}." : '.'))
            ->action('شوف الباقات · See the plans', $this->url)
            ->line('---')
            ->line(($asker !== '' ? $asker : 'Someone on your team')." would like to use {$name['en']} in {$workspace}".($plan !== null ? ", which is in the {$plan} plan." : '.'));
    }
}
