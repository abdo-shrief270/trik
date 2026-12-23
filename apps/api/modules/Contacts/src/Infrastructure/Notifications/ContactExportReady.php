<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Your contacts export is ready" (#78, E13), to the team member who asked, in their language. The link opens the contacts
 * page, where they download it signed in: never a bearer link in an email. Queued, after commit.
 */
final class ContactExportReady extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** Plain properties with defaults, so a notice queued by the previous release still reads. */
    public string $askedAt = '';

    public string $timezone = 'UTC';

    public function __construct(public readonly string $workspace, public readonly string $url, public readonly string $expires, public readonly int $rows)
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
        // the workspace name is typed by users: plain words only, never a link
        $with = ['workspace' => MailText::plain($this->workspace), 'count' => number_format($this->rows)];
        $t = 'contacts::mail.export.';

        return (new TrikMail(__($t.'title'), $with['workspace']))
            ->subject(__($t.'subject', $with))
            ->hello($this->recipientName)
            ->say(__($t.'line'))
            ->rows([
                ['label' => __($t.'file'), 'value' => __($t.'name', $with)],
                ['label' => __($t.'rows'), 'value' => trans_choice($t.'customers', $this->rows, $with)],
                $this->askedAt !== '' ? ['label' => __($t.'asked'), 'value' => MailText::moment($this->askedAt, $this->timezone)] : null,
                $this->expires !== '' ? ['label' => __($t.'until'), 'value' => MailText::moment($this->expires, $this->timezone)] : null,
            ])
            ->button(__($t.'action'), $this->url)
            ->fine(__($t.'safe'))
            ->footer(__($t.'why', $with), [__($t.'all') => MailLinks::app('/contacts?exports=1'), __('mail.help') => MailLinks::help()]);
    }
}
