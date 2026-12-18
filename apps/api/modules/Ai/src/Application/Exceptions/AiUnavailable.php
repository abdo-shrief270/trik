<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Exceptions;

use RuntimeException;

/**
 * The model can't be used now: no provider configured, the provider down or refusing, or a capability it lacks
 * (`code`: not-configured, provider-error, rate-limited, refused, unsupported). Features answer 503 `ai-unavailable`;
 * the agent hands the conversation to a person. Never carries customer text.
 */
final class AiUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = 'The AI model is not available right now.')
    {
        parent::__construct($message);
    }
}
