<?php

declare(strict_types=1);

namespace Modules\Media\Domain;

/**
 * What a file is to WhatsApp, with the types and sizes WhatsApp accepts for it (Cloud API "Supported media types").
 * Any of them may also be sent as a document.
 */
enum MediaKind: string
{
    case Image = 'image';
    case Video = 'video';
    case Audio = 'audio';
    case Document = 'document';
    case Sticker = 'sticker';

    /** @return list<string> the MIME types WhatsApp takes for this kind (documents: the common office types) */
    public function mimeTypes(): array
    {
        return match ($this) {
            self::Image => ['image/jpeg', 'image/png'],
            self::Video => ['video/mp4', 'video/3gpp'],
            self::Audio => ['audio/aac', 'audio/amr', 'audio/mpeg', 'audio/mp4', 'audio/ogg'],
            self::Sticker => ['image/webp'],
            self::Document => [
                'application/pdf', 'text/plain', 'text/csv',
                'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            ],
        };
    }

    /** WhatsApp's own limit, in bytes (images 5 MB, video and audio 16 MB, documents 100 MB, animated stickers 500 KB). */
    public function whatsAppMaxBytes(): int
    {
        return match ($this) {
            self::Image => 5 * 1024 * 1024,
            self::Video, self::Audio => 16 * 1024 * 1024,
            self::Document => 100 * 1024 * 1024,
            self::Sticker => 500 * 1024,
        };
    }

    /** The kind of an inbound WhatsApp message type, or null when the type carries no file. */
    public static function fromMessageType(string $type): ?self
    {
        return self::tryFrom($type);
    }
}
