<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

/**
 * A link button without a template (#66; session messages only, inside the 24-hour window). WhatsApp's limits: the
 * button's text 20 characters, the body 1,024, header and footer 60; the header may be text or an image (a link).
 */
final readonly class CtaUrlMessage implements OutgoingMessage
{
    public function __construct(
        public string $body,
        public string $displayText,
        public string $url,
        public ?string $header = null,
        public ?string $footer = null,
        public ?string $headerImage = null,
    ) {
        Limits::text($body, 1024, 'The body');
        Limits::text($displayText, 20, 'The button text');
        Limits::link($url, 'The link');
        Limits::optional($header, 60, 'The header');
        Limits::optional($footer, 60, 'The footer');
        Limits::link($headerImage, 'The header image');
        if ($header !== null && $headerImage !== null) {
            throw new \InvalidArgumentException('A header is either a text or an image.');
        }
    }

    public function type(): string
    {
        return 'interactive';
    }
}
