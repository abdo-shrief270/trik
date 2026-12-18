<?php

declare(strict_types=1);

namespace Modules\Media\Application;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Browsers record voice in WebM (Chrome, Edge) or Ogg (Firefox); WhatsApp plays Ogg/Opus as a voice note and has no
 * WebM. With ffmpeg (`MEDIA_FFMPEG_PATH`) a WebM recording is re-encoded to Ogg/Opus after its scan; without it the
 * recording stays WebM and is sent as a document (MediaObject::sendableKind). Safari records MP4/AAC, which WhatsApp
 * takes as audio already.
 */
final class VoiceNotes
{
    public function __construct(private readonly MediaLibrary $library) {}

    public static function available(): bool
    {
        $path = config('media.ffmpeg');

        return is_string($path) && $path !== '' && is_executable($path);
    }

    /** Converts in place; leaves the WebM as it is when ffmpeg is missing or fails. */
    public function convert(string $mediaId, string $localWebm): bool
    {
        if (! self::available()) {
            return false;
        }
        $out = (string) tempnam(sys_get_temp_dir(), 'trik-voice-').'.ogg';
        try {
            $result = Process::timeout(60)->run([
                (string) config('media.ffmpeg'), '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-i', $localWebm, '-vn', '-map_metadata', '-1', '-c:a', 'libopus', '-b:a', '32k', '-f', 'ogg', $out,
            ]);
            if (! $result->successful() || ! is_file($out) || (int) filesize($out) === 0) {
                Log::warning('media.voice_conversion_failed', ['media_id' => $mediaId, 'exit_code' => $result->exitCode()]);

                return false;
            }
            $this->library->replaceWith($mediaId, $out, 'audio/ogg');

            return true;
        } finally {
            @unlink($out);
        }
    }
}
