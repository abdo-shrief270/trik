<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

use InvalidArgumentException;

/**
 * One product from the number's Meta catalogue (#66): WhatsApp shows its picture, name and price from the catalogue.
 * Body up to 1,024 characters, footer 60.
 */
final readonly class ProductMessage implements OutgoingMessage
{
    public function __construct(
        public string $catalogId,
        public string $productRetailerId,
        public ?string $body = null,
        public ?string $footer = null,
    ) {
        if (preg_match('/^\d{1,64}$/', $catalogId) !== 1) {
            throw new InvalidArgumentException('A catalogue id is digits only.');
        }
        if ($productRetailerId === '' || mb_strlen($productRetailerId) > 100) {
            throw new InvalidArgumentException('A product needs its catalogue id (SKU), up to 100 characters.');
        }
        Limits::optional($body, 1024, 'The body');
        Limits::optional($footer, 60, 'The footer');
    }

    public function type(): string
    {
        return 'interactive';
    }
}
