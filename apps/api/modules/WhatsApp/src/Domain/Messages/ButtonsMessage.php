<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

use InvalidArgumentException;

/**
 * Up to three reply buttons, e.g. Confirm / Change / Cancel on an order card. WhatsApp's limits: body 1,024 characters,
 * header and footer 60, a button's title 20 (unique) and its id 256. The header may be text or an image (a link).
 */
final readonly class ButtonsMessage implements OutgoingMessage
{
    /** @param array<string, string> $buttons reply id => title (max 20 characters) */
    public function __construct(
        public string $body,
        public array $buttons,
        public ?string $header = null,
        public ?string $footer = null,
        public ?string $headerImage = null,
    ) {
        if ($buttons === [] || count($buttons) > 3) {
            throw new InvalidArgumentException('A buttons message needs 1 to 3 buttons.');
        }

        foreach ($buttons as $id => $title) {
            if ((string) $id === '' || mb_strlen((string) $id) > 256 || mb_strlen(trim($title)) < 1 || mb_strlen($title) > 20) {
                throw new InvalidArgumentException('Button ids must be set (up to 256 characters) and titles 1 to 20 characters.');
            }
        }
        if (count(array_unique(array_map('mb_strtolower', $buttons))) !== count($buttons)) {
            throw new InvalidArgumentException('Button titles must differ.');
        }
        Limits::text($body, 1024, 'The body');
        Limits::optional($header, 60, 'The header');
        Limits::optional($footer, 60, 'The footer');
        if ($header !== null && $headerImage !== null) {
            throw new InvalidArgumentException('A header is either a text or an image.');
        }
        Limits::link($headerImage, 'The header image');
    }

    public function type(): string
    {
        return 'interactive';
    }
}
