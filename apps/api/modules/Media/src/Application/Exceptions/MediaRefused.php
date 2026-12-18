<?php

declare(strict_types=1);

namespace Modules\Media\Application\Exceptions;

use RuntimeException;

/** A file Trik won't keep (`too_large`): the message says why instead of showing it. */
final class MediaRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Media refused: {$reason}");
    }
}
