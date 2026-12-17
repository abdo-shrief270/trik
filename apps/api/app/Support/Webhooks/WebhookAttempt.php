<?php

declare(strict_types=1);

namespace App\Support\Webhooks;

/** What one webhook call did: `error` is null for a delivery (a 2xx), otherwise a stable code. */
final readonly class WebhookAttempt
{
    public function __construct(
        public ?int $status,
        public ?string $excerpt,
        public ?string $error,
        public int $durationMs,
    ) {}

    public function delivered(): bool
    {
        return $this->error === null;
    }

    /** Errors no retry fixes: the address became unsafe, or the secret can't be read any more. */
    public function permanent(): bool
    {
        return in_array($this->error, ['unsafe-url', 'secret-unreadable'], true);
    }
}
