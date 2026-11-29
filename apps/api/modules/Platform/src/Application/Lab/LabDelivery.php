<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

/**
 * A synthetic webhook, as the real sender would deliver it. Secrets are not in it: `path` may hold `{number}` /
 * `{hook}` and `signing` says how LabSigner completes it at send time, so what's stored with a run is safe to show.
 */
final readonly class LabDelivery
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $refs  what the trace follows
     */
    public function __construct(
        public string $path,
        public array $headers,
        public string $body,
        public string $signing,
        public array $refs,
        public string $method = 'POST',
    ) {}

    /** @return array{method: string, path: string, headers: array<string, string>, body: string} */
    public function toStored(): array
    {
        return ['method' => $this->method, 'path' => $this->path, 'headers' => $this->headers, 'body' => $this->body]; // the exact bytes: signatures and EasyOrders' delivery id hash them
    }
}
