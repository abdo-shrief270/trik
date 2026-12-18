<?php

declare(strict_types=1);

namespace Modules\Media\Application;

use DateTimeInterface;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Domain\MediaStatus;

/** A stored file as other modules see it (no disk or path). */
final readonly class MediaObject
{
    public function __construct(
        public string $id,
        public string $workspaceId,
        public MediaKind $kind,
        public string $purpose,
        public string $source,
        public MediaStatus $status,
        public string $mime,
        public int $size,
        public string $sha256,
        public string $filename,
        public ?string $uploadedBy,
        public ?string $messageId,
        public ?DateTimeInterface $createdAt,
        public ?string $convertedFrom = null,
    ) {}

    /**
     * The kind WhatsApp gets: a browser voice recording that couldn't be converted (WebM) goes as a document, since
     * WhatsApp has no WebM audio.
     */
    public function sendableKind(): MediaKind
    {
        return $this->mime === 'audio/webm' ? MediaKind::Document : $this->kind;
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'status' => $this->status->value,
            'mime_type' => $this->mime,
            'size' => $this->size,
            'filename' => $this->filename,
            'source' => $this->source,
            'voice' => $this->kind === MediaKind::Audio && ($this->convertedFrom === 'audio/webm' || $this->mime === 'audio/ogg'),
            'sent_as' => $this->sendableKind()->value,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
        ];
    }
}
