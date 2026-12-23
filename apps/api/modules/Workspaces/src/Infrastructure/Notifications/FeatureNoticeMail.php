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
use Modules\Workspaces\Domain\FeatureNames;

/**
 * The feature notices (feature flags v2), in the person's language: `ready` to the person who asked "tell me when it's
 * ready", once, when the feature turns on for their shop; `upgrade` to the workspace's owners when a teammate asks for
 * a plan that includes a feature. Queued after the change commits. Names typed by users are reduced to plain words.
 */
final class FeatureNoticeMail extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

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
        $names = FeatureNames::of($this->feature);
        $feature = MailText::rtl() ? $names['ar'] : $names['en'];
        $workspace = MailText::plain($this->workspace);
        $links = [__('mail.help') => MailLinks::help()];

        if ($this->kind === 'ready') {
            $with = ['feature' => $feature, 'workspace' => $workspace];

            return (new TrikMail(__('workspaces::mail.feature_ready.title', $with), $workspace))
                ->subject(__('workspaces::mail.feature_ready.subject', $with))
                ->hello($this->recipientName)
                ->say(__('workspaces::mail.feature_ready.line', $with))
                ->button(__('workspaces::mail.feature_ready.action'), $this->url)
                ->footer(__('workspaces::mail.feature_ready.why', $with), $links);
        }

        $asker = MailText::plain($this->asker);
        $with = ['feature' => $feature, 'workspace' => $workspace, 'asker' => $asker !== '' ? $asker : __('workspaces::mail.upgrade.someone')];
        $plan = $this->plan !== null ? MailText::plain(ucfirst($this->plan)) : null;

        return (new TrikMail(__('workspaces::mail.upgrade.title', $with), $workspace))
            ->subject(__('workspaces::mail.upgrade.subject', $with))
            ->hello($this->recipientName)
            ->say(__('workspaces::mail.upgrade.line', $with))
            ->rows([
                ['label' => __('workspaces::mail.upgrade.feature'), 'value' => $feature],
                $plan !== null ? ['label' => __('workspaces::mail.upgrade.plan'), 'value' => $plan] : null,
            ])
            ->button(__('workspaces::mail.upgrade.action'), $this->url)
            ->footer(__('workspaces::mail.upgrade.why', $with), $links);
    }
}
