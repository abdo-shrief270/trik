<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

use InvalidArgumentException;

/**
 * A list of choices behind one button (#66). WhatsApp's limits: 1 to 10 sections and at most 10 rows in all; a section
 * title up to 24 characters (required with more than one section); a row's id up to 200 (unique), title 24, description
 * 72; the button 20; body 4,096; header and footer 60 (text only).
 */
final readonly class ListMessage implements OutgoingMessage
{
    public const MAX_ROWS = 10;

    /**
     * @param  list<array{title?: string|null, rows: list<array{id: string, title: string, description?: string|null}>}>  $sections
     */
    public function __construct(
        public string $body,
        public string $button,
        public array $sections,
        public ?string $header = null,
        public ?string $footer = null,
    ) {
        Limits::text($body, 4096, 'The body');
        Limits::text($button, 20, 'The button');
        Limits::optional($header, 60, 'The header');
        Limits::optional($footer, 60, 'The footer');
        if ($sections === [] || count($sections) > 10) {
            throw new InvalidArgumentException('A list needs 1 to 10 sections.');
        }
        $ids = [];
        foreach ($sections as $section) {
            $title = $section['title'] ?? null;
            if (count($sections) > 1 && ($title === null || trim($title) === '')) {
                throw new InvalidArgumentException('Each section needs a title when there is more than one.');
            }
            Limits::optional($title, 24, 'A section title');
            if ($section['rows'] === []) {
                throw new InvalidArgumentException('Each section needs at least one row.');
            }
            foreach ($section['rows'] as $row) {
                if ($row['id'] === '' || mb_strlen($row['id']) > 200) {
                    throw new InvalidArgumentException('A row id must be 1 to 200 characters.');
                }
                Limits::text($row['title'], 24, 'A row title');
                Limits::optional($row['description'] ?? null, 72, 'A row description');
                $ids[] = $row['id'];
            }
        }
        if (count($ids) > self::MAX_ROWS) {
            throw new InvalidArgumentException('A list has at most '.self::MAX_ROWS.' rows in all.');
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Row ids must be unique.');
        }
    }

    public function type(): string
    {
        return 'interactive';
    }
}
