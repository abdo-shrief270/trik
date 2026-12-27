<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Events;

/**
 * Meta said until when everything sent to these customers is free: they came from an ad that opens WhatsApp, and the business answered. Once per
 * batch of deliveries, published like the batch's other events (Reactions). Each customer's newest message that said it.
 */
final readonly class FreeEntryWindowsSeen
{
    /** @param array<array-key, array{until: int, at: int}> $windows the customer's number => the end, and when that message was sent (Unix seconds) */
    public function __construct(public string $workspaceId, public array $windows) {}
}
