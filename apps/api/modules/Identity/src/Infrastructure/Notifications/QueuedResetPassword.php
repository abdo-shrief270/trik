<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Notifications;

use App\Support\Http\Device;
use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\TrikMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Identity\Infrastructure\Models\User;

/** Sent from the queue, so a mail outage never fails or slows the request (see QueuedVerifyEmail). */
final class QueuedResetPassword extends ResetPassword implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** When it was asked, and from which browser and system. Plain properties, so one queued by the previous release still reads. */
    public string $askedAt = '';

    public ?string $browser = null;

    public ?string $os = null;

    public function __construct(string $token, string $userAgent = '')
    {
        parent::__construct($token);
        $this->askedAt = now()->toIso8601String();
        ['browser' => $this->browser, 'os' => $this->os] = Device::of($userAgent);
        $this->afterCommit();
    }

    /**
     * E2, in the person's language (#89): Laravel switches to it while sending (User::preferredLocale()).
     *
     * @param  User  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');
        $device = match (true) {
            $this->browser !== null && $this->os !== null => __('identity::mail.device', ['browser' => $this->browser, 'os' => $this->os]),
            default => $this->browser ?? $this->os,
        };

        return (new TrikMail(__('identity::mail.reset.title')))
            ->subject(__('identity::mail.reset.subject'))
            ->hello((string) $notifiable->name)
            ->say(__('identity::mail.reset.line'))
            ->rows([
                $this->askedAt !== '' ? ['label' => __('identity::mail.reset.asked'), 'value' => MailText::moment($this->askedAt, 'Africa/Cairo')] : null,
                $device !== null ? ['label' => __('identity::mail.reset.from'), 'value' => is_string($device) ? $device : ''] : null,
                ['label' => __('identity::mail.reset.works'), 'value' => __('identity::mail.reset.expires', ['count' => $minutes])],
            ])
            ->button(__('identity::mail.reset.action'), $this->resetUrl($notifiable))
            ->fine(__('identity::mail.reset.ignore'))
            ->footer(__('identity::mail.reset.why', ['email' => MailText::ltr((string) $notifiable->email)]),
                [__('mail.help') => MailLinks::help(), __('mail.privacy') => MailLinks::privacy()]);
    }
}
