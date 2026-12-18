<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

use InvalidArgumentException;

/**
 * Several products from the number's Meta catalogue (#66). WhatsApp's limits: a text header (required, 60 characters),
 * a body (required, 1,024), 1 to 10 sections with a title (24) each, at most 30 products in all.
 */
final readonly class ProductListMessage implements OutgoingMessage
{
    public const MAX_PRODUCTS = 30;

    /** @param list<array{title: string, products: list<string>}> $sections product retailer ids (SKUs) per section */
    public function __construct(
        public string $catalogId,
        public string $header,
        public string $body,
        public array $sections,
        public ?string $footer = null,
    ) {
        if (preg_match('/^\d{1,64}$/', $catalogId) !== 1) {
            throw new InvalidArgumentException('A catalogue id is digits only.');
        }
        Limits::text($header, 60, 'The header');
        Limits::text($body, 1024, 'The body');
        Limits::optional($footer, 60, 'The footer');
        if ($sections === [] || count($sections) > 10) {
            throw new InvalidArgumentException('A product list needs 1 to 10 sections.');
        }
        $all = [];
        foreach ($sections as $section) {
            Limits::text($section['title'], 24, 'A section title');
            if ($section['products'] === []) {
                throw new InvalidArgumentException('Each section needs at least one product.');
            }
            array_push($all, ...$section['products']);
        }
        if (count($all) > self::MAX_PRODUCTS) {
            throw new InvalidArgumentException('A product list has at most '.self::MAX_PRODUCTS.' products.');
        }
    }

    public function type(): string
    {
        return 'interactive';
    }
}
