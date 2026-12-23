<?php

declare(strict_types=1);

namespace App\Support\Mail;

use Illuminate\Notifications\Messages\MailMessage;

/**
 * Every email Trik sends (ui-refresh E1–E16): one layout (resources/views/mail/trik.blade.php) and a list of blocks,
 * drawn in the order they were added. Tables and inline styles for Outlook, Gmail and Apple Mail; a plain-text part
 * from the same blocks; Arabic right to left. Everything is escaped by the layout: pass text, never HTML
 * (`**bold**` and MailText::ltr() are the only marks).
 *
 * It stays a MailMessage: introLines and outroLines hold the same content as text, one line a row.
 *
 * @phpstan-import-type Row from MailContent
 */
final class TrikMail extends MailMessage
{
    public readonly MailContent $content;

    /** @param string $context what stands beside the logo: the workspace's name (typed by people: pass it plain) */
    public function __construct(string $title, string $context = '')
    {
        $this->content = new MailContent($title, $context);
        $this->view(['html' => 'mail.trik', 'text' => 'mail.trik-text']);
    }

    public static function forStaff(string $title): self
    {
        $mail = new self($title, 'Trik HQ');
        $mail->content->staff = true;

        return $mail;
    }

    /** "Hello Laila," or "Hello," */
    public function hello(string $name = ''): self
    {
        $first = MailText::firstName($name);
        $this->greeting = (string) ($first !== '' ? __('mail.hello_name', ['name' => $first]) : __('mail.hello'));
        $this->content->greets = true;
        $this->content->blocks[] = ['type' => 'text', 'text' => $this->greeting];

        return $this;
    }

    /** A paragraph. */
    public function say(string $line): self
    {
        $this->content->blocks[] = ['type' => 'text', 'text' => $line];
        $this->line($line);

        return $this;
    }

    /** Small grey print, under the button. */
    public function fine(string $line): self
    {
        $this->content->blocks[] = ['type' => 'fine', 'text' => $line];
        $this->line($line);

        return $this;
    }

    /** @param list<Row|null> $rows null rows are left out: a value Trik doesn't have is never invented */
    public function rows(array $rows): self
    {
        $rows = array_values(array_filter($rows, fn (?array $r): bool => $r !== null));
        if ($rows === []) {
            return $this;
        }
        $this->content->blocks[] = ['type' => 'rows', 'rows' => $rows];
        foreach ($rows as $row) {
            $this->line(MailContent::rowText($row));
        }

        return $this;
    }

    /** @param 'info'|'warn'|'bad' $tone */
    public function note(string $tone, string $text): self
    {
        $this->content->blocks[] = ['type' => 'note', 'tone' => $tone, 'text' => $text];
        $this->line($text);

        return $this;
    }

    public function meter(int $percent, string $start, string $end): self
    {
        $this->content->blocks[] = ['type' => 'meter', 'percent' => max(0, min(100, $percent)), 'tone' => $percent >= 100 ? 'bad' : 'warn', 'start' => $start, 'end' => $end];
        $this->line("{$start} {$end}");

        return $this;
    }

    public function file(string $name, string $detail): self
    {
        $this->content->blocks[] = ['type' => 'file', 'name' => $name, 'detail' => $detail];
        $this->line("{$name} ({$detail})");

        return $this;
    }

    public function button(string $text, string $url): self
    {
        $this->content->blocks[] = ['type' => 'button', 'text' => $text, 'url' => $url];
        $this->action($text, $url);

        return $this;
    }

    /** Fine print ending in the address itself, for people whose mail app won't open the button. */
    public function copyLink(string $text, string $url): self
    {
        $this->content->blocks[] = ['type' => 'link', 'text' => $text, 'url' => $url];

        return $this;
    }

    /**
     * Why this person got it, and where to change that.
     *
     * @param  array<string, string>  $links  text => url
     */
    public function footer(string $why, array $links): self
    {
        $this->content->why = $why;
        foreach ($links as $text => $url) {
            $this->content->links[] = ['text' => (string) $text, 'url' => $url];
        }

        return $this;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return [...parent::data(), 'mail' => $this->content]; // not $this: a view renders a Renderable it is given
    }

    /** The plain-text part. */
    public function plainText(): string
    {
        return $this->content->plainText();
    }
}
