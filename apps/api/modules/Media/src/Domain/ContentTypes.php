<?php

declare(strict_types=1);

namespace Modules\Media\Domain;

/**
 * What a file really is, from its sniffed type (never the browser's word or the name), and which kind it can be sent as.
 * Pure: the caller sniffs the bytes (finfo) and passes the result.
 */
final class ContentTypes
{
    /** Types a browser may render in place; everything else is served as a download. */
    public const INLINE = [
        'image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/3gpp',
        'audio/aac', 'audio/amr', 'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/webm',
    ];

    /** Never stored from an upload, whatever the kind: things a browser or an OS would run. */
    private const DANGEROUS = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/javascript', 'text/javascript', 'application/x-msdownload',
        'application/x-dosexec', 'application/x-executable', 'application/x-sharedlib', 'application/x-mach-binary',
        'application/x-elf', 'application/java-archive', 'application/x-sh', 'text/x-shellscript', 'application/x-msi',
    ];

    private const ALIASES = [
        'audio/x-m4a' => 'audio/mp4', 'audio/m4a' => 'audio/mp4', 'audio/x-hx-aac-adts' => 'audio/aac', 'audio/x-aac' => 'audio/aac',
        'audio/mp3' => 'audio/mpeg', 'audio/x-mpeg' => 'audio/mpeg', 'application/ogg' => 'audio/ogg', 'audio/opus' => 'audio/ogg',
        'audio/x-amr' => 'audio/amr', 'video/x-m4v' => 'video/mp4', 'image/jpg' => 'image/jpeg', 'image/pjpeg' => 'image/jpeg',
        'text/x-csv' => 'text/csv', 'application/csv' => 'text/csv',
    ];

    private const BY_EXTENSION = [
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'csv' => 'text/csv',
    ];

    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
        'audio/aac' => 'aac', 'audio/amr' => 'amr', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/ogg' => 'ogg',
        'audio/webm' => 'webm', 'application/pdf' => 'pdf', 'text/plain' => 'txt', 'text/csv' => 'csv',
        'application/msword' => 'doc', 'application/vnd.ms-excel' => 'xls', 'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];

    /**
     * The sniffed type, normalised: aliases folded, and the containers libmagic can't tell apart settled by the file's
     * extension (an OOXML document sniffs as a zip, an old Office file as CDFV2; a browser's voice recording as video/webm).
     */
    public static function normalise(string $sniffed, ?string $filename = null, ?MediaKind $asKind = null): string
    {
        $mime = strtolower(trim(explode(';', $sniffed)[0]));
        $mime = self::ALIASES[$mime] ?? $mime;
        $ext = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));

        if (in_array($mime, ['application/zip', 'application/x-zip-compressed', 'application/octet-stream', 'application/cdfv2', 'application/vnd.ms-office', 'application/x-ole-storage'], true)
            && isset(self::BY_EXTENSION[$ext]) && $ext !== 'csv') {
            return self::BY_EXTENSION[$ext];
        }
        if ($mime === 'text/plain' && $ext === 'csv') {
            return 'text/csv';
        }
        // a voice note recorded in the browser (MediaRecorder): an audio-only WebM, which libmagic calls video/webm
        if ($mime === 'video/webm' && $asKind === MediaKind::Audio) {
            return 'audio/webm';
        }

        return $mime;
    }

    public static function dangerous(string $mime): bool
    {
        return in_array($mime, self::DANGEROUS, true);
    }

    /**
     * The kind an uploaded file is sent as: the one asked for when the type fits it (any accepted type may go as a
     * document), else the kind its type belongs to. Null: WhatsApp takes this type as nothing (refuse it).
     */
    public static function kindFor(string $mime, ?MediaKind $asked = null): ?MediaKind
    {
        if (self::dangerous($mime)) {
            return null;
        }
        if ($asked === MediaKind::Audio && $mime === 'audio/webm') {
            return MediaKind::Audio; // a voice recording: converted, or sent as a document (MediaLibrary::sendable)
        }
        $natural = null;
        foreach ([MediaKind::Image, MediaKind::Sticker, MediaKind::Video, MediaKind::Audio, MediaKind::Document] as $kind) {
            if (in_array($mime, $kind->mimeTypes(), true)) {
                $natural = $kind;
                break;
            }
        }
        if ($natural === null) {
            return null;
        }
        if ($asked === null || $asked === $natural) {
            return $natural;
        }

        return $asked === MediaKind::Document ? MediaKind::Document : null;
    }

    public static function extension(string $mime): string
    {
        return self::EXTENSIONS[$mime] ?? 'bin';
    }

    public static function inline(string $mime): bool
    {
        return in_array($mime, self::INLINE, true);
    }
}
