<?php

declare(strict_types=1);

namespace App\Support\Events\Outbox;

/** Sends nothing and accepts everything: the rows are stamped as published (tests, or to drain a backlog on purpose). */
final class NullTransport implements OutboxTransport
{
    public function name(): string
    {
        return 'null';
    }

    public function publish(array $messages): void {}
}
