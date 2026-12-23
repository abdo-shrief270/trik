<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Notifications;

use App\Support\Mail\MailLinks;
use App\Support\Mail\MailText;
use App\Support\Mail\ToPerson;
use App\Support\Mail\TrikMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A number health alert (#54) to the workspace's owners (E9), in the person's language. From the queue, after the change
 * commits. Names typed by people (workspace, number label) are reduced to plain words, never a link.
 */
final class NumberAlertNotice extends Notification implements ShouldQueue
{
    use Queueable;
    use ToPerson;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /** Plain properties with defaults, so a notice queued by the previous release still reads. */
    public string $phone = '';

    /** Customers a day (WhatsApp's messaging tier); null when it has no limit or isn't known. */
    public ?int $limit = null;

    public string $at = '';

    public string $timezone = 'Africa/Cairo';

    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $kind,
        public readonly string $workspace,
        public readonly string $number,
        public readonly string $url,
        public readonly array $data = [],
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
        $label = MailText::plain($this->number);
        $phone = MailText::plain($this->phone);
        // a label is a name ("Main line"); without one the number itself is the label
        $named = $phone !== '' && $label !== '' && $label !== $phone;
        $isPhone = preg_match('/^[+\d\s()-]+$/', $label) === 1;
        $name = $isPhone ? MailText::ltr($label) : $label;
        $kind = match ($this->kind) {
            'tier_limit_near', 'quality_dropped', 'number_restricted', 'number_flagged' => $this->kind,
            default => 'name_declined',
        };
        $used = is_numeric($this->data['used'] ?? null) ? number_format((int) $this->data['used']) : '?';
        $limit = is_numeric($this->data['limit'] ?? null) ? (int) $this->data['limit'] : $this->limit;
        $t = 'whatsapp::mail.number.';
        $k = $t.$kind.'.';
        $with = ['workspace' => $ws, 'number' => $name, 'used' => $used, 'limit' => $limit !== null ? number_format($limit) : '?'];
        [$was, $quality, $tone] = [self::quality($this->data['from'] ?? null), self::quality($this->data['to'] ?? null), strtoupper((string) (is_scalar($this->data['to'] ?? null) ? $this->data['to'] : '')) === 'RED' ? 'bad' : 'warn'];
        $declined = is_string($this->data['verified_name'] ?? null) ? MailText::plain($this->data['verified_name']) : '';

        return (new TrikMail(__($k.'title', $with), $ws))
            ->subject(__($k.'subject', $with))
            ->hello($this->recipientName)
            ->say(__($k.'line', $with))
            ->rows([
                ['label' => __($t.'number'), 'value' => $named ? MailText::ltr($phone).' · '.$name : $name],
                $kind === 'quality_dropped' && $quality !== null
                    ? ['label' => __($t.'quality'), 'value' => $quality, 'tone' => $tone, ...($was !== null ? ['was' => (string) __($t.'was', ['quality' => $was])] : [])] : null,
                $kind === 'tier_limit_near' ? ['label' => __($t.'used'), 'value' => $used, 'total' => true] : null,
                $limit !== null && $kind !== 'name_declined' ? ['label' => __($t.'limit'), 'value' => __($t.'per_day', $with)] : null,
                $kind === 'name_declined' && $declined !== '' ? ['label' => __($t.'name'), 'value' => $declined] : null,
                $this->at !== '' ? ['label' => __($t.'changed'), 'value' => MailText::moment($this->at, $this->timezone)] : null,
            ])
            ->note(in_array($kind, ['number_restricted', 'number_flagged'], true) ? 'bad' : 'warn', __($k.'do'))
            ->button(__($t.'action'), $this->url)
            ->footer(__($t.'why', $with), [__($t.'settings') => MailLinks::app('/settings/whatsapp'), __('mail.help') => MailLinks::help('connect-whatsapp')]);
    }

    /** Meta's rating (GREEN, YELLOW, RED) in words; null when it isn't one of them. */
    private static function quality(mixed $rating): ?string
    {
        $key = is_string($rating) ? strtolower($rating) : '';

        return in_array($key, ['green', 'yellow', 'red'], true) ? (string) __('whatsapp::mail.number.ratings.'.$key) : null;
    }
}
