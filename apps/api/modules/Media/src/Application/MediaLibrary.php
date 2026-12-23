<?php

declare(strict_types=1);

namespace Modules\Media\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Modules\Media\Application\Exceptions\MediaRefused;
use Modules\Media\Application\Jobs\ScanMedia;
use Modules\Media\Domain\ContentTypes;
use Modules\Media\Domain\FileName;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Domain\MediaStatus;
use Modules\Media\Domain\ScanResult;
use Modules\Media\Infrastructure\Models\MediaFile;
use Throwable;

/**
 * The workspace's stored files (#94). Everything is private on the media disk (`media.disk`): stored under a random
 * name, typed by its bytes, counted in `media_usage`, scanned on the queue before it is served or sent, and deleted when
 * its retention ends. Call inside the workspace.
 */
final class MediaLibrary
{
    public const PURPOSE_MESSAGE = 'message';

    public const PURPOSE_DEPOSIT_PROOF = 'deposit_proof';

    /** A provider's media id is reused this long (Meta keeps an uploaded file 30 days). */
    private const PROVIDER_ID_DAYS = 25;

    /** Extensions never kept from a name, whatever the bytes are. */
    private const RISKY_EXTENSIONS = ['exe', 'bat', 'cmd', 'com', 'scr', 'js', 'mjs', 'vbs', 'html', 'htm', 'xhtml', 'svg', 'sh', 'msi', 'jar', 'ps1', 'php', 'apk', 'dll', 'lnk', 'hta'];

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * An uploaded file (an agent's attachment, a deposit proof). Typed by its bytes; refused when WhatsApp takes that
     * type as nothing (or not as the kind asked for), when over its kind's limit, or over the workspace's quota. The same
     * file uploaded again by the same person before it was used comes back as the first copy (a retried upload).
     *
     * @param  list<string>|null  $allowedTypes  only these sniffed types (the kind is then $asKind)
     *
     * @throws Problem 413 `media-too-large`, 415 `media-type-not-allowed`, 422 `media-empty`, 409 `media-quota-reached`
     */
    public function storeUpload(UploadedFile $file, string $purpose, ?string $userId, ?MediaKind $asKind = null, ?array $allowedTypes = null, ?int $maxBytes = null): MediaObject
    {
        $local = (string) $file->getRealPath();
        $original = $file->getClientOriginalName();
        if ((int) filesize($local) === 0) {
            throw Problem::unprocessable('media-empty', 'The file is empty.');
        }
        $mime = ContentTypes::normalise(self::sniff($local), $original, $asKind);

        $kind = $allowedTypes !== null
            ? (in_array($mime, $allowedTypes, true) ? ($asKind ?? MediaKind::Document) : null)
            : ContentTypes::kindFor($mime, $asKind);
        if ($kind === null) {
            throw Problem::make(415, 'media-type-not-allowed', 'WhatsApp doesn\'t take this type of file'.($asKind !== null ? ' as '.$asKind->value : '').'.', ['mime_type' => $mime]);
        }

        $size = (int) filesize($local);
        $max = $maxBytes ?? $this->maxBytes($kind);
        if ($size > $max) {
            throw Problem::make(413, 'media-too-large', 'The file is larger than '.self::human($max).', the most WhatsApp takes for this kind of file.', ['max_bytes' => $max]);
        }

        $sha = (string) hash_file('sha256', $local);
        $filename = FileName::sanitise($original, ContentTypes::extension($mime));
        if ($purpose === self::PURPOSE_MESSAGE && $userId !== null) {
            $twin = MediaFile::query()->where('uploaded_by', $userId)->where('sha256', $sha)->whereNull('attached_at')
                ->where('status', '!=', MediaStatus::Deleted->value)->where('purpose', $purpose)->where('kind', $kind->value)
                ->where('filename', $filename)->where('created_at', '>', now()->subHours(max(1, (int) config('media.unattached_hours', 24))))
                ->first();
            if ($twin !== null) {
                return self::object($twin);
            }
        }

        $expires = $purpose === self::PURPOSE_MESSAGE ? now()->addHours(max(1, (int) config('media.unattached_hours', 24))) : null;

        return $this->put($local, $mime, $size, $sha, $kind, $purpose, 'upload', $filename, $userId, $expires);
    }

    /**
     * A file a customer sent (downloaded from the provider). Kept whatever its type (it is scanned, and anything a
     * browser could run is served as a download), within its kind's limit.
     *
     * `$synthetic`: a System Lab file (ADR 0014: Trik's own fixed bytes, never a customer's), recorded clean without a
     * scan so the Lab's load runs never wait on, or fill the queue for, a scanner.
     *
     * @throws MediaRefused `too_large`
     */
    public function storeInbound(string $contents, MediaKind $kind, ?string $filename, bool $synthetic = false): MediaObject
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'trik-media-');
        try {
            file_put_contents($local, $contents);

            return $this->storeInboundFile($local, $kind, $filename, $synthetic);
        } finally {
            @unlink($local);
        }
    }

    /**
     * The same, from a file on this machine (a download streamed to disk: the bytes are never all in memory). The caller
     * keeps and deletes `$local`.
     *
     * @throws MediaRefused `too_large`
     */
    public function storeInboundFile(string $local, MediaKind $kind, ?string $filename, bool $synthetic = false): MediaObject
    {
        clearstatcache(true, $local);
        $size = (int) filesize($local);
        if ($size > $this->maxBytes($kind)) {
            throw new MediaRefused('too_large');
        }
        $mime = ContentTypes::normalise(self::sniff($local), $filename, $kind);
        $ext = ContentTypes::extension($mime);
        $given = strtolower(pathinfo((string) $filename, PATHINFO_EXTENSION));
        if ($ext === 'bin' && preg_match('/^[a-z0-9]{1,8}$/', $given) === 1 && ! in_array($given, self::RISKY_EXTENSIONS, true)) {
            $ext = $given;
        }
        $retention = (int) config('media.retention_days', 180);

        return $this->put($local, $mime, $size, (string) hash_file('sha256', $local), $kind, self::PURPOSE_MESSAGE, 'inbound',
            FileName::sanitise($filename ?? $kind->value, $ext), null, $retention > 0 ? now()->addDays($retention) : null, $synthetic);
    }

    public function find(string $id): ?MediaObject
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $row = MediaFile::query()->find($id);

        return $row === null ? null : self::object($row);
    }

    /**
     * The API shape of each file, for a page of messages (one query).
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    public function summaries(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn (string $id): bool => Str::isUuid($id))));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (MediaFile::query()->whereIn('id', $ids)->get() as $row) {
            $out[$row->id] = self::object($row)->toApi();
        }

        return $out;
    }

    /** The file is now part of a message: it is kept for the retention period from now. */
    public function attach(string $id, string $messageId): void
    {
        $retention = (int) config('media.retention_days', 180);
        MediaFile::query()->whereKey($id)->update([
            'message_id' => $messageId, 'attached_at' => now(), 'updated_at' => now(),
            'expires_at' => $retention > 0 ? now()->addDays($retention) : null,
        ]);
    }

    /** @return array{disk: string, path: string} where the bytes are (for modules that keep their own reference) */
    public function location(string $id): array
    {
        $row = MediaFile::query()->findOrFail($id);

        return ['disk' => $row->disk, 'path' => $row->path];
    }

    /** @return resource */
    public function readStream(string $id)
    {
        $row = MediaFile::query()->findOrFail($id);
        $stream = Storage::disk($row->disk)->readStream($row->path);
        if (! is_resource($stream)) {
            throw new \RuntimeException('The file can\'t be read from the media disk.');
        }

        return $stream;
    }

    /**
     * A short-lived link to a clean file: S3 presigns its own (the bytes never pass through Trik); the local disk gets
     * Trik's signed route, which streams it.
     *
     * @return array{url: string, expires_at: string}
     */
    public function temporaryUrl(MediaObject $file): array
    {
        $row = MediaFile::query()->findOrFail($file->id);
        $expires = now()->addSeconds(max(30, (int) config('media.url_ttl_seconds', 300)));
        if (config("filesystems.disks.{$row->disk}.driver") === 's3') {
            $url = Storage::disk($row->disk)->temporaryUrl($row->path, $expires, [
                'ResponseContentType' => self::servedType($row->mime),
                'ResponseContentDisposition' => self::disposition($row->mime, $row->filename),
                'ResponseCacheControl' => 'private, no-store',
            ]);
        } else {
            $url = rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('media.content', $expires, ['workspace' => $row->workspace_id, 'media' => $row->id], false);
        }

        return ['url' => $url, 'expires_at' => $expires->toIso8601String()];
    }

    /** The provider's media id for this file on a number, while still valid (uploaded less than 25 days ago). */
    public function providerId(string $id, string $numberId): ?string
    {
        $entry = MediaFile::query()->find($id)?->provider_ids[$numberId] ?? null;
        if (! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['at'] ?? null)) {
            return null;
        }

        return now()->subDays(self::PROVIDER_ID_DAYS)->lt($entry['at']) ? $entry['id'] : null;
    }

    public function rememberProviderId(string $id, string $numberId, string $providerId): void
    {
        DB::update('update media_files set provider_ids = (case when jsonb_typeof(provider_ids) = \'object\' then provider_ids else \'{}\'::jsonb end) || jsonb_build_object(?::text, jsonb_build_object(\'id\', ?::text, \'at\', ?::text)), updated_at = now() where id = ?',
            [$numberId, $providerId, now()->toIso8601String(), $id]);
    }

    /** The scanner's verdict: clean files are served and sent; infected ones are moved to quarantine. */
    public function recordScan(string $id, ScanResult $result, string $scanner): void
    {
        $row = MediaFile::query()->find($id);
        if ($row === null || $row->status !== MediaStatus::Pending) {
            return;
        }
        if (! $result->infected) {
            // only while still pending: a file erased during the scan stays erased
            MediaFile::query()->whereKey($id)->where('status', MediaStatus::Pending->value)
                ->update(['status' => MediaStatus::Clean->value, 'scanner' => $scanner, 'scanned_at' => now(), 'updated_at' => now()]);

            return;
        }

        $quarantined = 'quarantine/'.$row->path;
        try {
            Storage::disk($row->disk)->move($row->path, $quarantined);
        } catch (Throwable $e) {
            report($e); // still never served: the status decides
            $quarantined = $row->path;
        }
        $recorded = DB::transaction(function () use ($id, $row, $result, $scanner, $quarantined): bool {
            $current = MediaFile::query()->lockForUpdate()->find($id);
            if ($current === null || $current->status !== MediaStatus::Pending) {
                if ($current === null || $current->status === MediaStatus::Deleted) {
                    // erased during the scan: the bytes moved to quarantine go too
                    DB::afterCommit(fn () => Storage::disk($row->disk)->delete($quarantined));
                }

                return false;
            }
            $current->forceFill([
                'status' => MediaStatus::Infected, 'scanner' => $scanner, 'scanned_at' => now(), 'scan_signature' => $result->signature,
                'path' => $quarantined, 'expires_at' => now()->addDays(max(1, (int) config('media.quarantine_days', 30))),
            ])->save();

            return true;
        });
        if (! $recorded) {
            return;
        }
        Log::warning('media.infected', ['workspace_id' => $row->workspace_id, 'media_id' => $row->id, 'signature' => $result->signature, 'source' => $row->source]);
    }

    /** The scanner never answered after every retry: never served. */
    public function markScanFailed(string $id): void
    {
        MediaFile::query()->whereKey($id)->where('status', MediaStatus::Pending->value)->update(['status' => MediaStatus::Failed->value, 'updated_at' => now()]);
    }

    /** Replaces a file's bytes with a converted copy (a WebM voice recording → Ogg/Opus). */
    public function replaceWith(string $id, string $localPath, string $mime): void
    {
        $row = MediaFile::query()->findOrFail($id);
        $size = (int) filesize($localPath);
        $path = (string) preg_replace('/\.[a-z0-9]+$/', '', $row->path).'.'.ContentTypes::extension($mime);
        $stream = self::open($localPath);
        try {
            Storage::disk($row->disk)->writeStream($path, $stream);
        } finally {
            fclose($stream);
        }
        DB::transaction(function () use ($row, $size, $path, $mime, $localPath): void {
            $old = $row->path;
            $delta = $size - $row->size;
            $row->forceFill([
                'path' => $path, 'mime' => $mime, 'size' => $size, 'sha256' => (string) hash_file('sha256', $localPath), 'converted_from' => $row->mime,
                'filename' => FileName::sanitise($row->filename, ContentTypes::extension($mime)),
            ])->save();
            $this->count($row->workspace_id, 0, $delta);
            if ($old !== $path) {
                DB::afterCommit(fn () => Storage::disk($row->disk)->delete($old));
            }
        });
    }

    /**
     * Deletes the bytes (retention, privacy erasure) and keeps the row as `deleted`, so a message still says it had a
     * file. Returns how many were deleted.
     *
     * @param  list<string>  $ids
     */
    public function delete(array $ids): int
    {
        $deleted = 0;
        foreach (MediaFile::query()->whereIn('id', $ids)->where('status', '!=', MediaStatus::Deleted->value)->get() as $row) {
            try {
                Storage::disk($row->disk)->delete($row->path);
            } catch (Throwable $e) {
                report($e);

                continue; // left for the next sweep
            }
            DB::transaction(function () use ($row): void {
                $row->forceFill(['status' => MediaStatus::Deleted, 'deleted_at' => now(), 'expires_at' => null, 'provider_ids' => []])->save();
                $this->count($row->workspace_id, -1, -$row->size);
            });
            $deleted++;
        }

        return $deleted;
    }

    /**
     * A privacy erasure (#293): the files' rows become `deleted` with nothing left that names or identifies the person
     * (the sender's file name, the content hash, provider ids), the workspace's usage gives their bytes back, and the
     * bytes are deleted once the caller's transaction commits (so a rolled-back erasure leaves every file as it was). A
     * delete the disk refuses is reported (the error tracker), and the orphan sweep removes it if the file is recent
     * (its row says `deleted`). Returns how many files were erased.
     *
     * @param  list<string>  $ids
     */
    public function erase(array $ids): int
    {
        $ids = array_values(array_filter($ids, fn (string $id): bool => Str::isUuid($id)));
        if ($ids === []) {
            return 0;
        }
        $workspace = $this->tenant->require();

        return DB::transaction(function () use ($ids, $workspace): int {
            $rows = MediaFile::query()->whereIn('id', $ids)->where('status', '!=', MediaStatus::Deleted->value)->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                return 0;
            }
            $objects = [];
            $bytes = 0;
            foreach ($rows as $row) {
                $objects[] = [$row->disk, $row->path];
                $bytes += $row->size;
                $row->forceFill([
                    'status' => MediaStatus::Deleted, 'deleted_at' => now(), 'expires_at' => null, 'provider_ids' => [], 'scan_signature' => null,
                    'filename' => FileName::sanitise($row->kind->value, pathinfo($row->filename, PATHINFO_EXTENSION)), 'sha256' => str_repeat('0', 64),
                ])->save();
            }
            $this->count($workspace, -$rows->count(), -$bytes);
            DB::afterCommit(function () use ($objects): void {
                foreach ($objects as [$disk, $path]) {
                    try {
                        Storage::disk($disk)->delete($path);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

            return $rows->count();
        });
    }

    /**
     * Deletes this workspace's bytes that no file row stands for (#94 review): a store whose surrounding transaction
     * rolled back after the bytes were written (a deposit proof whose deposit failed to save: the row goes with the
     * rollback, the object stays), a worker killed between the write and the commit, a delete whose bytes outlived its
     * row. Looks only at `<workspace>/<yyyy>/<mm>/<uuid>.<ext>` objects of this month and the last days of the one
     * before (media:prune runs daily), older than `media.orphan_hours` (the id is a UUIDv7: its time is in the name, so
     * no request per object). An object is kept while a live row points at it; a converted voice note written but not yet
     * committed (a row with another path) is kept while its object is younger than the grace period.
     */
    public function sweepOrphans(string $disk, int $limit = 5000): int
    {
        $workspace = $this->tenant->require();
        $graceHours = max(1, (int) config('media.orphan_hours', 6));
        $cutoff = now()->subHours($graceHours);
        $storage = Storage::disk($disk);

        /** @var array<string, list<string>> $candidates id => its objects */
        $candidates = [];
        foreach (array_unique([now()->format('Y/m'), now()->subHours($graceHours + 48)->format('Y/m')]) as $month) {
            $prefix = $workspace.'/'.$month.'/';
            foreach ($storage->files($workspace.'/'.$month) as $path) {
                if (preg_match('~^'.preg_quote($prefix, '~').'([0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12})\.[a-z0-9]{1,8}$~', $path, $m) !== 1) {
                    continue; // not a name this library writes: never touched
                }
                if ((int) hexdec(substr(str_replace('-', '', $m[1]), 0, 12)) > $cutoff->getTimestampMs()) {
                    continue; // young: its transaction may still be open
                }
                $candidates[$m[1]][] = $path;
            }
        }

        $deleted = 0;
        foreach (array_chunk(array_keys($candidates), 500) as $ids) {
            $rows = MediaFile::query()->whereIn('id', $ids)->get(['id', 'path', 'status'])->keyBy('id');
            foreach ($ids as $id) {
                $row = $rows->get($id);
                foreach ($candidates[$id] as $path) {
                    if ($row !== null && $row->status !== MediaStatus::Deleted && ($row->path === $path || $storage->lastModified($path) > $cutoff->getTimestamp())) {
                        continue;
                    }
                    try {
                        $storage->delete($path);
                    } catch (Throwable $e) {
                        report($e);

                        continue;
                    }
                    if (++$deleted >= $limit) {
                        break 3; // the rest on the next run
                    }
                }
            }
        }
        if ($deleted > 0) {
            Log::info('media.orphans_deleted', ['workspace_id' => $workspace, 'disk' => $disk, 'files' => $deleted]);
        }

        return $deleted;
    }

    /** @return array{files: int, bytes: int} */
    public function usage(): array
    {
        $row = DB::table('media_usage')->where('workspace_id', $this->tenant->require())->first(['files', 'bytes']);

        return ['files' => (int) ($row->files ?? 0), 'bytes' => (int) ($row->bytes ?? 0)];
    }

    public function maxBytes(MediaKind $kind): int
    {
        $kb = config('media.max_kb.'.$kind->value);

        return min($kind->whatsAppMaxBytes(), is_numeric($kb) && (int) $kb > 0 ? (int) $kb * 1024 : $kind->whatsAppMaxBytes());
    }

    /** What a response says the bytes are: their type when a browser may show it, else a plain download. */
    public static function servedType(string $mime): string
    {
        return ContentTypes::inline($mime) ? $mime : 'application/octet-stream';
    }

    public static function disposition(string $mime, string $filename): string
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);

        return (ContentTypes::inline($mime) ? 'inline' : 'attachment').'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($filename);
    }

    public static function object(MediaFile $row): MediaObject
    {
        return new MediaObject($row->id, $row->workspace_id, $row->kind, $row->purpose, $row->source, $row->status, $row->mime, $row->size,
            $row->sha256, $row->filename, $row->uploaded_by, $row->message_id, $row->created_at, $row->converted_from);
    }

    private function put(string $local, string $mime, int $size, string $sha, MediaKind $kind, string $purpose, string $source, string $filename, ?string $userId, ?DateTimeInterface $expires, bool $synthetic = false): MediaObject
    {
        $workspace = $this->tenant->require();
        // a first look before the bytes are written (no lock: most refusals never touch the disk); the check that
        // counts is the one inside the transaction below
        self::checkWorkspaceQuota($this->usage()['bytes'] + $size);
        $member = $source === 'upload' && $purpose === self::PURPOSE_MESSAGE ? $userId : null;
        $this->checkMemberQuota($member, $size);

        $id = (string) Str::uuid7();
        $disk = (string) config('media.disk', 'media');
        $path = $workspace.'/'.now()->format('Y/m').'/'.$id.'.'.ContentTypes::extension($mime);
        $stream = self::open($local);
        try {
            Storage::disk($disk)->writeStream($path, $stream, ['visibility' => 'private']);
        } finally {
            fclose($stream);
        }

        try {
            $row = DB::transaction(function () use ($id, $workspace, $kind, $purpose, $source, $disk, $path, $mime, $size, $sha, $filename, $userId, $expires, $synthetic, $member): MediaFile {
                // the usage row first: the upsert locks it until the commit, so concurrent stores in this workspace take
                // turns here and each sees the bytes of those before it (an over-quota store rolls its count back); the
                // member's sum below is read under the same lock
                self::checkWorkspaceQuota($this->count($workspace, 1, $size));
                $this->checkMemberQuota($member, $size);
                $row = new MediaFile;
                $row->forceFill([
                    'id' => $id, 'workspace_id' => $workspace, 'kind' => $kind, 'purpose' => $purpose, 'source' => $source,
                    'status' => $synthetic ? MediaStatus::Clean : MediaStatus::Pending, 'scanner' => $synthetic ? 'lab' : null,
                    'scanned_at' => $synthetic ? now() : null, 'disk' => $disk, 'path' => $path, 'mime' => $mime, 'size' => $size, 'sha256' => $sha,
                    'filename' => $filename, 'uploaded_by' => $userId, 'expires_at' => $expires,
                ])->save();
                if (! $synthetic) {
                    ScanMedia::dispatch($id)->afterCommit();
                }

                return $row;
            });
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($path);
            throw $e;
        }

        return self::object($row);
    }

    /**
     * Moves the workspace's usage and returns its bytes after the move. The row stays locked until the transaction ends
     * (the upsert takes it, whether it inserts or updates), so the returned total is exact for the caller's check.
     */
    private function count(string $workspace, int $files, int $bytes): int
    {
        $row = DB::connection()->selectOne(
            'insert into media_usage (workspace_id, files, bytes, updated_at) values (?, greatest(0, ?), greatest(0, ?), now())
             on conflict (workspace_id) do update set files = greatest(0, media_usage.files + ?), bytes = greatest(0, media_usage.bytes + ?), updated_at = now()
             returning bytes',
            [$workspace, $files, $bytes, $files, $bytes],
            false,
        );

        return is_object($row) && isset($row->bytes) ? (int) $row->bytes : 0;
    }

    /**
     * A member's uploads not sent yet (message files only: what one person can park for `media.unattached_hours`) stay
     * within `media.member_quota_mb`. Sent files count against the workspace's quota only; deposit proofs and customers'
     * files have no member quota.
     *
     * @throws Problem 409 `media-quota-reached` (`scope: member`)
     */
    private function checkMemberQuota(?string $userId, int $size): void
    {
        $quota = (int) config('media.member_quota_mb', 0);
        if ($quota <= 0 || $userId === null) {
            return;
        }
        // the dedupe index (workspace_id, uploaded_by, sha256) where attached_at is null and status <> 'deleted'
        $held = (int) MediaFile::query()->where('uploaded_by', $userId)->whereNull('attached_at')->where('status', '!=', MediaStatus::Deleted->value)
            ->where('purpose', self::PURPOSE_MESSAGE)->sum('size');
        if ($held + $size > $quota * 1024 * 1024) {
            throw Problem::make(409, 'media-quota-reached', 'You have '.self::human($held).' of files uploaded and not sent yet. Send them, or wait: unsent files are removed after '.max(1, (int) config('media.unattached_hours', 24)).' hours.', ['scope' => 'member', 'held_bytes' => $held, 'quota_bytes' => $quota * 1024 * 1024]);
        }
    }

    /** @throws Problem 409 `media-quota-reached` when the workspace would keep more than `media.workspace_quota_mb` */
    private static function checkWorkspaceQuota(int $bytesAfter): void
    {
        $quota = (int) config('media.workspace_quota_mb', 0);
        if ($quota > 0 && $bytesAfter > $quota * 1024 * 1024) {
            throw Problem::make(409, 'media-quota-reached', 'This workspace has used all its file storage. Older files are removed as they expire.', ['scope' => 'workspace']);
        }
    }

    /** @return resource */
    private static function open(string $path)
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('The uploaded file can\'t be read.');
        }

        return $stream;
    }

    private static function sniff(string $path): string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) ? $mime : 'application/octet-stream';
    }

    private static function human(int $bytes): string
    {
        return $bytes >= 1024 * 1024 ? round($bytes / 1024 / 1024, 1).' MB' : round($bytes / 1024).' KB';
    }
}
