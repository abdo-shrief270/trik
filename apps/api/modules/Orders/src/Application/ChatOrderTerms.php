<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

/** What an agent settled in the order form of a chat (Selling, #112) beyond the order's own fields; ChatOrders::create() takes it. */
final readonly class ChatOrderTerms
{
    public function __construct(
        /** a deposit is asked for with the order: it starts out waiting for it, and no confirmation message goes out */
        public bool $awaitingDeposit = false,
        /** @var list<string> what the team should see on it from the start (the order's `checks`) */
        public array $checks = [],
        /** @var list<array{type: string, data: array<string, mixed>}> on the timeline after `created`, with the agent's name */
        public array $decisions = [],
    ) {}
}
