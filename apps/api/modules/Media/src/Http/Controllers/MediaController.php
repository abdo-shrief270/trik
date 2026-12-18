<?php

declare(strict_types=1);

namespace Modules\Media\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Application\MediaObject;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Domain\MediaStatus;
use Modules\Media\Infrastructure\Models\MediaFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files for conversations (#94, #65): upload one to send, read one, get a short-lived link to its bytes. Only message
 * files: deposit proofs are read through their deposit. An upload nobody has sent yet is its uploader's only.
 */
final class MediaController
{
    /** Uploads a workspace may make a minute (after the workspace check, so a forged header never spends another's). */
    private const UPLOADS_PER_MINUTE = 120;

    public function store(Request $request, MediaLibrary $library, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file'],
            'kind' => ['sometimes', 'nullable', 'in:image,video,audio,document,sticker'],
        ]);
        $key = 'media-uploads:'.$tenant->require();
        if (RateLimiter::tooManyAttempts($key, self::UPLOADS_PER_MINUTE)) {
            throw new Problem(429, 'rate-limited', 'Too Many Requests', 'Too many uploads this minute. Try again shortly.', [], ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw Problem::invalid(['file' => ['The file did not arrive whole. Try again.']]);
        }
        $object = $library->storeUpload($file, MediaLibrary::PURPOSE_MESSAGE, self::userId($request), isset($data['kind']) ? MediaKind::from($data['kind']) : null);

        return response()->json(['data' => $object->toApi()], 201);
    }

    public function show(Request $request, string $media, MediaLibrary $library): JsonResponse
    {
        return response()->json(['data' => $this->visible($request, $media, $library)->toApi()]);
    }

    /** A link to the bytes that works for `media.url_ttl_seconds` (5 minutes), for a clean file only. */
    public function url(Request $request, string $media, MediaLibrary $library): JsonResponse
    {
        $object = $this->visible($request, $media, $library);
        match ($object->status) {
            MediaStatus::Clean => null,
            MediaStatus::Pending => throw Problem::conflict('media-not-ready', 'The file is still being checked for viruses. Try again in a few seconds.'),
            MediaStatus::Infected => throw Problem::conflict('media-quarantined', 'A virus was found in this file: it is kept apart and never shown.'),
            MediaStatus::Failed => throw Problem::conflict('media-scan-failed', 'The file could not be checked for viruses, so it is not shown.'),
            MediaStatus::Deleted => throw Problem::make(410, 'media-deleted', 'This file was removed when its retention period ended.'),
        };

        return response()->json(['data' => $library->temporaryUrl($object)]);
    }

    /**
     * The bytes, for a signed link (no session: an <img> or <audio> tag can't send one). The signature covers the
     * workspace and the file, and expires; the file must still be clean, a message file, in a workspace that has media.
     */
    public function content(string $workspace, string $media, TenantContext $tenant): StreamedResponse
    {
        if (! Str::isUuid($workspace) || ! Str::isUuid($media) || WorkspaceStatus::suspended($workspace) || ! Features::enabled('media', $workspace)) {
            throw Problem::notFound();
        }
        $row = $tenant->run($workspace, fn (): ?MediaFile => MediaFile::query()->find($media));
        if ($row === null || $row->purpose !== MediaLibrary::PURPOSE_MESSAGE || ! $row->status->servable()) {
            throw Problem::notFound();
        }
        $stream = Storage::disk($row->disk)->readStream($row->path);
        if (! is_resource($stream)) {
            throw Problem::notFound();
        }

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => MediaLibrary::servedType($row->mime),
            'Content-Length' => (string) $row->size,
            'Content-Disposition' => MediaLibrary::disposition($row->mime, $row->filename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-site',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** A message file of this workspace (row-level security), and an unsent upload only for whoever uploaded it. */
    private function visible(Request $request, string $media, MediaLibrary $library): MediaObject
    {
        $object = $library->find($media);
        if ($object === null || $object->purpose !== MediaLibrary::PURPOSE_MESSAGE
            || ($object->source === 'upload' && $object->messageId === null && $object->uploadedBy !== self::userId($request))) {
            throw Problem::notFound();
        }

        return $object;
    }

    private static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
