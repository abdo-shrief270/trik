<?php

declare(strict_types=1);

namespace App\Support\Automations;

/**
 * Will a published keyword rule (Automations, #131) answer this customer text? Team's welcome message asks before it
 * greets: a specific answer wins over a generic greeting (the away message still goes: the customer should know nobody
 * is there). Cached per workspace; no query on a cache hit.
 */
interface KeywordAnswers
{
    public function answers(string $workspaceId, ?string $text): bool;
}
