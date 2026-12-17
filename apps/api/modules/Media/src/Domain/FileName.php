<?php

declare(strict_types=1);

namespace Modules\Media\Domain;

/**
 * A file name safe to store, show and send: no path, no control or direction-override characters (an "invoice‮fdp.exe"
 * trick), none of < > : " / \ | ? *, at most 100 characters before the extension, and the extension of what the bytes
 * really are (never the one the sender typed). Arabic and other letters are kept.
 */
final class FileName
{
    public const MAX_BASE = 100;

    public static function sanitise(?string $name, string $extension): string
    {
        $name = mb_scrub((string) $name, 'UTF-8');
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = (string) preg_replace('/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $name);
        $name = (string) preg_replace('/[<>:"\/|?*]/', '_', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .\t");

        $dot = mb_strrpos($name, '.');
        $base = $dot === false ? $name : mb_substr($name, 0, $dot);
        $base = trim(mb_substr(trim($base, ' .'), 0, self::MAX_BASE), ' .');
        $extension = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $extension)) ?: 'bin';

        return ($base === '' ? 'file' : $base).'.'.$extension;
    }
}
