<?php

declare(strict_types=1);

namespace Modules\Channels\Domain\Meta;

/** What a webhook says about one of the business's own posts (W16): its text, picture and address, whatever it carries. */
final readonly class InboundPost
{
    public function __construct(
        public string $postId,
        public ?string $caption,
        public ?string $pictureUrl,
        public ?string $permalinkUrl,
        public ?int $timestamp,
    ) {}
}
