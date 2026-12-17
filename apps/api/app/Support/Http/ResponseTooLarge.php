<?php

declare(strict_types=1);

namespace App\Support\Http;

use RuntimeException;
use Throwable;

/** An answer passed ResponseLimit's cap: the transfer was stopped and the body is not used. */
final class ResponseTooLarge extends RuntimeException
{
    public function __construct(public readonly int $maxBytes, public readonly ?int $status = null, ?Throwable $previous = null)
    {
        $size = $maxBytes >= 1048576 ? round($maxBytes / 1048576, 1).' MB' : max(1, intdiv($maxBytes, 1024)).' KB';
        parent::__construct("The answer was larger than {$size} and was not read.", 0, $previous);
    }
}
