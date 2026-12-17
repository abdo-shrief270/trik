<?php

declare(strict_types=1);

namespace Modules\Automations\Application\Jobs;

use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Automations\Application\AutomationIndex;
use Modules\Automations\Application\Enrollment;
use Modules\Automations\Domain\TriggerType;
use Modules\Inbox\Application\ConversationReader;

/** A person tagged a conversation (#247): the "contact tagged" automations for those tags. */
final class HandleTagged implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @param list<string> $tagIds */
    public function __construct(public readonly string $conversationId, public readonly array $tagIds) {}

    public function handle(ConversationReader $conversations, Enrollment $enrollment, TenantContext $tenant): void
    {
        $contactId = $conversations->contactOf($this->conversationId);
        if ($contactId === null) {
            return;
        }
        $minute = now()->format('YmdHi'); // tagged again later starts again (a duplicate within the minute doesn't)
        foreach (AutomationIndex::forTriggers($tenant->require(), [TriggerType::ContactTagged]) as $a) {
            $tag = $a['params']['tag_id'] ?? null;
            if (is_string($tag) && in_array($tag, $this->tagIds, true)) {
                // the key names the customer: the run key is unique per automation, across its customers
                $enrollment->enter($a['id'], $contactId, TriggerType::ContactTagged, "tag:{$tag}:{$contactId}:{$minute}", ['tag_id' => $tag, 'conversation_id' => $this->conversationId]);
            }
        }
    }
}
