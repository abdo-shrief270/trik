<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Exceptions;

use RuntimeException;

/** An inbound file over Trik's limit for its kind: not downloaded. */
final class MediaTooLarge extends RuntimeException
{
    public function __construct(public readonly int $size, public readonly int $limit)
    {
        parent::__construct("The file is {$size} bytes, over the {$limit} bytes allowed.");
    }
}
