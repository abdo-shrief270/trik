<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

/** Sends finished (signed) deliveries to the intake and returns the answers. */
interface LabTransport
{
    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: mixed, ms: int}
     */
    public function send(string $method, string $path, array $headers, string $body): array;

    /**
     * Many deliveries at once, at most $concurrency in flight (load runs). Status 0 means the request never got an
     * answer (refused, timed out); ms is each request's own time.
     *
     * @param  list<array{path: string, headers: array<string, string>, body: string}>  $requests
     * @return list<array{status: int, ms: float}>
     */
    public function sendMany(array $requests, int $concurrency): array;
}
