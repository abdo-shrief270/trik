<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain;

/**
 * A file downloaded from the provider: in memory (`contents`) or streamed to a temporary file on this machine (`path`,
 * the Cloud API adapters: documents go up to 100 MB, never held whole in PHP's memory). Whoever asked for it deletes
 * `path` when done.
 */
final readonly class MediaFile
{
    public function __construct(public string $mimeType, public string $contents = '', public ?string $path = null) {}

    public function size(): int
    {
        return $this->path !== null ? (int) filesize($this->path) : strlen($this->contents);
    }

    /** The bytes in memory (tests and small files). */
    public function bytes(): string
    {
        return $this->path !== null ? (string) file_get_contents($this->path) : $this->contents;
    }
}
