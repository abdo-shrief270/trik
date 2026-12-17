<?php

declare(strict_types=1);

namespace Modules\Media\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Application\Contracts\VirusScanner;
use Modules\Media\Application\Exceptions\ScannerUnavailable;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Application\VoiceNotes;
use Modules\Media\Domain\MediaStatus;
use Modules\Media\Infrastructure\Models\MediaFile;
use Throwable;

/**
 * Scans one stored file (queued in its workspace when the file is stored). A scanner that is down or slow is retried
 * for about four hours; the file stays pending (never served or sent) meanwhile, and `failed` after the last try. A
 * browser voice recording (WebM) is converted to an Ogg/Opus voice note once clean, when ffmpeg is there.
 */
final class ScanMedia implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 12;

    public int $timeout = 120;

    public function __construct(public readonly string $mediaId)
    {
        $this->onQueue((string) config('media.queue', 'default'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60, 120, 300, 600, 900, 1800, 3600, 3600, 3600];
    }

    public function handle(VirusScanner $scanner, MediaLibrary $library, VoiceNotes $voice): void
    {
        $row = MediaFile::query()->find($this->mediaId);
        if ($row === null || $row->status !== MediaStatus::Pending) {
            return;
        }

        [$local, $temporary] = $this->localCopy($row);
        try {
            $result = $scanner->scan($local); // ScannerUnavailable: retried with the backoff above
            $library->recordScan($row->id, $result, $scanner->name());
            if (! $result->infected && $row->mime === 'audio/webm') {
                $voice->convert($row->id, $local);
            }
        } finally {
            if ($temporary) {
                @unlink($local);
            }
        }
    }

    public function failed(?Throwable $e): void
    {
        app(MediaLibrary::class)->markScanFailed($this->mediaId);
    }

    /**
     * A path on this machine, and whether it is a temporary copy. The bytes must be all there: a copy cut short (a
     * dropped connection to the bucket) or a truncated file would be scanned in part and could pass as clean, so it is
     * no verdict (retried) instead.
     *
     * @return array{0: string, 1: bool}
     *
     * @throws ScannerUnavailable
     */
    private function localCopy(MediaFile $row): array
    {
        $disk = Storage::disk($row->disk);
        if (config("filesystems.disks.{$row->disk}.driver") === 'local') {
            $path = $disk->path($row->path);
            clearstatcache(true, $path);
            if (! is_file($path) || (int) filesize($path) !== $row->size) {
                throw new ScannerUnavailable('The stored file is missing or not whole: it is not scanned.');
            }

            return [$path, false];
        }
        $local = (string) tempnam(sys_get_temp_dir(), 'trik-scan-');
        $in = $disk->readStream($row->path);
        $out = fopen($local, 'wb');
        $copied = is_resource($in) && is_resource($out) ? stream_copy_to_stream($in, $out) : false;
        is_resource($in) && fclose($in);
        is_resource($out) && fclose($out);
        if ($copied === false || $copied !== $row->size) {
            @unlink($local);
            throw new ScannerUnavailable('The file could not be read whole from the media disk: it is not scanned.');
        }

        return [$local, true];
    }
}
