<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Exceptions;

use RuntimeException;

/**
 * Meta answered with an error, or didn't answer. `retryable`: a timeout, a 5xx or a rate limit. `code` is stable for
 * the API: `window-closed` (outside the messaging window), `token-invalid` (the Page token expired or was revoked),
 * `recipient-unavailable`, `rate-limited`, `meta-unavailable` (Meta down, or never reached), `meta-no-answer` (the
 * request reached Meta but no answer came back: it may have been carried out), `meta-error`.
 *
 * `outcomeUnknown`: the request reached Meta and its answer does not prove that nothing was done (a read timeout, a
 * dropped answer, a 5xx, a success without the id). A caller that holds a claim keeps it then (see mayHaveBeenCarriedOut).
 */
final class MetaRequestFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'meta-error',
        public readonly bool $retryable = false,
        public readonly bool $outcomeUnknown = false,
    ) {
        parent::__construct($message);
    }

    /** Meta may have carried the request out: only an answer that proves nothing was done lets a claim go at once. */
    public function mayHaveBeenCarriedOut(): bool
    {
        return $this->outcomeUnknown || $this->errorCode === 'meta-no-answer';
    }
}
