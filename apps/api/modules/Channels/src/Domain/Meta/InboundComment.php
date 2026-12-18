<?php

declare(strict_types=1);

namespace Modules\Channels\Domain\Meta;

/** A new comment on a Page's or Instagram account's post or ad (#274), normalised. */
final readonly class InboundComment
{
    public function __construct(
        public string $commentId,
        public ?string $postId,
        public ?string $parentId,
        public ?string $authorId,
        public ?string $authorName,
        public string $text,
        public int $timestamp,
    ) {}
}
