<?php

declare(strict_types=1);

namespace App\Support\Mail;

/**
 * What an email says, block by block: what the layout draws (resources/views/mail/trik.blade.php) and the plain-text
 * part. Built through TrikMail.
 *
 * @phpstan-type Row array{label: string, value: string, total?: bool, was?: string, tone?: 'warn'|'bad'|'ok'}|array{section: string}
 * @phpstan-type Block array{type: 'text'|'fine', text: string}
 *     |array{type: 'rows', rows: list<Row>}
 *     |array{type: 'note', tone: 'info'|'warn'|'bad', text: string}
 *     |array{type: 'meter', percent: int, tone: 'warn'|'bad', start: string, end: string}
 *     |array{type: 'file', name: string, detail: string}
 *     |array{type: 'button', text: string, url: string}
 *     |array{type: 'link', text: string, url: string}
 */
final class MailContent
{
    /** @var list<Block> */
    public array $blocks = [];

    /** Why the person got it. */
    public string $why = '';

    /** @var list<array{text: string, url: string}> */
    public array $links = [];

    /** The red "Staff" mark: an email to Trik's own staff. */
    public bool $staff = false;

    /** The first line is a greeting: the inbox preview starts after it. */
    public bool $greets = false;

    public function __construct(public readonly string $title, public readonly string $context) {}

    /** The plain-text part. */
    public function plainText(): string
    {
        $out = [mb_strtoupper('trik').($this->staff ? ' · Staff' : '').($this->context !== '' ? ' · '.$this->context : ''), $this->title];
        foreach ($this->blocks as $b) {
            $out[] = match ($b['type']) {
                'text', 'fine', 'note' => $b['text'],
                'rows' => implode("\n", array_map(self::rowText(...), $b['rows'])),
                'meter' => "{$b['start']} {$b['end']} ({$b['percent']}%)",
                'file' => "{$b['name']} ({$b['detail']})",
                'button' => "{$b['text']}:\n{$b['url']}",
                'link' => $b['text'], // the address is already under the button's text
            };
        }
        $out[] = '--';
        $out[] = $this->why;
        $out[] = implode("\n", [...array_map(fn (array $l): string => "{$l['text']}: {$l['url']}", $this->links), (string) __('mail.address')]);

        return MailText::text(implode("\n\n", $out))."\n";
    }

    /** @param Row $row */
    public static function rowText(array $row): string
    {
        if (isset($row['section'])) {
            return $row['section'];
        }

        return $row['label'].': '.(isset($row['was']) ? $row['was'].' ' : '').$row['value'];
    }
}
