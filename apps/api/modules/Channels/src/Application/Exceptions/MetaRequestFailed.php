<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Exceptions;

use RuntimeException;

/**
 * Meta answered with an error, or didn't answer. `retryable`: a timeout, a 5xx or a rate limit. `code` is stable for
 * the API: `window-closed` (outside the messaging window), `token-invalid` (the Page token expired or was revoked),
 * `recipient-unavailable`, `rate-limited`, `meta-unavailable` (Meta down, or never reached), `meta-no-answer` (the
 * request reached Meta but no answer came back: it may have been carried out), `meta-error`.
 */
final class MetaRequestFailed extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'meta-error', public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
