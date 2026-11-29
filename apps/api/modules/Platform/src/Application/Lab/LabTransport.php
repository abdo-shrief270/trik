<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

/** Sends a finished (signed) delivery to the intake and returns the answer. */
interface LabTransport
{
    /**
     * @param  array<string, string>  $headers
     * @return array{status: int, body: mixed, ms: int}
     */
    public function send(string $method, string $path, array $headers, string $body): array;
}
