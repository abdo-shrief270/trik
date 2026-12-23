<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;

/**
 * What makes two requests "the same body" for an Idempotency-Key (the members' middleware and KeyIdempotency for API
 * keys). A JSON or form body is its raw bytes. A multipart upload (#94) is compared by its fields and its files' field
 * names, client names, sizes and SHA-256, not its raw bytes: the boundary is random on every try, and PHP doesn't keep
 * the raw body of a multipart request at all (getContent() is empty, so every multipart body would look the same).
 */
final class RequestFingerprint
{
    public static function of(Request $request): string
    {
        return hash('sha256', self::source($request));
    }

    public static function source(Request $request): string
    {
        if ($request->files->count() === 0 && ! str_starts_with(strtolower((string) $request->headers->get('Content-Type', '')), 'multipart/form-data')) {
            return $request->getContent();
        }
        $files = [];
        foreach (Arr::dot($request->allFiles()) as $field => $file) {
            if ($file instanceof UploadedFile) {
                $path = $file->getRealPath();
                $files[$field] = [$file->getClientOriginalName(), $file->getSize(), is_string($path) && $path !== '' ? hash_file('sha256', $path) : null];
            }
        }
        ksort($files);
        $fields = $request->request->all();
        ksort($fields);

        $body = ['fields' => $fields, 'files' => $files];
        // bytes that aren't UTF-8 (a field or a file's name) have no JSON: serialised instead, never a 500
        $json = json_encode($body);

        return 'multipart:'.($json === false ? serialize($body) : $json);
    }
}
