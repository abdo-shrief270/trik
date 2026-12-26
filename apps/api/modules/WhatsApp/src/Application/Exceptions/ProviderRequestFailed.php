<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Exceptions;

use RuntimeException;
use Throwable;

final class ProviderRequestFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable,
        public readonly ?int $httpStatus = null,
        public readonly ?string $providerCode = null,
        ?Throwable $previous = null,
        /** Seconds the provider asked to wait (its Retry-After), when it said. */
        public readonly ?int $retryAfter = null,
        /**
         * The request left and no clear answer came (a timeout, a lost connection, a gateway's 5xx): the provider may have
         * done what it was asked. A campaign never sends such a message again (DrainBroadcast); a single message is.
         */
        public readonly bool $mayHaveArrived = false,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Throttling (#330): the provider's rate limit for the number, the WABA or one recipient. The number should pause,
     * not just this message.
     */
    public function throttled(): bool
    {
        return $this->httpStatus === 429 || in_array($this->providerCode, ['4', '80007', '130429', '131056'], true);
    }

    /** @return array{message: string, retryable: bool, http_status: int|null, code: string|null} */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'retryable' => $this->retryable,
            'http_status' => $this->httpStatus,
            'code' => $this->providerCode,
        ];
    }
}
