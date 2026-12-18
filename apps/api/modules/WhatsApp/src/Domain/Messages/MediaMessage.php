<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain\Messages;

use InvalidArgumentException;

/**
 * An image, video, audio, document or sticker: by link, by the provider's media id, or a file stored in Trik (#65,
 * `fileId`: uploaded to the provider by the send job, after its virus scan).
 */
final readonly class MediaMessage implements OutgoingMessage
{
    public const KINDS = ['image', 'video', 'audio', 'document', 'sticker'];

    public function __construct(
        public string $kind,
        public ?string $link = null,
        public ?string $mediaId = null,
        public ?string $caption = null,
        public ?string $filename = null,
        public ?string $fileId = null,
    ) {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Unknown media kind: {$kind}");
        }

        if (count(array_filter([$link, $mediaId, $fileId], fn (?string $v): bool => $v !== null)) !== 1) {
            throw new InvalidArgumentException('Give one of a link, a media id or a file.');
        }
        if ($caption !== null && mb_strlen($caption) > 1024) {
            throw new InvalidArgumentException('A caption is at most 1,024 characters.');
        }
    }

    public function type(): string
    {
        return $this->kind;
    }

    /** The same message sent with the provider's media id (once the stored file is uploaded). */
    public function withMediaId(string $mediaId, string $kind, ?string $filename): self
    {
        return new self($kind, null, $mediaId, in_array($kind, ['audio', 'sticker'], true) ? null : $this->caption, $kind === 'document' ? $filename : null);
    }
}
