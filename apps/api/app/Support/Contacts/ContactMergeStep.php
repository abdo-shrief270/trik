<?php

declare(strict_types=1);

namespace App\Support\Contacts;

/**
 * One module's part of merging two customers (#273, #236): moves what points at the source contact (and, when both had
 * a conversation, at the source's conversation) to the target, inside the merge's transaction, and says what it moved so
 * the merge can be undone within its window. Implementations update their own tables only, by id, and never fail on an
 * empty move. Registered with ContactMergeSteps (class names, resolved per call: Octane-safe).
 */
interface ContactMergeStep
{
    /**
     * @param  array{from: string, into: string}|null  $conversation  the source's conversation folded into the target's
     *                                                                (null when at most one of them had one: it simply moved with its contact)
     * @return array<string, mixed> what was moved (JSON), handed back to undo()
     */
    public function merge(string $sourceId, string $targetId, ?array $conversation): array;

    /**
     * Puts back what merge() moved, as far as it still points at the target (inside the undo's transaction).
     *
     * @param  array{from: string, into: string}|null  $conversation
     * @param  array<string, mixed>  $moved
     */
    public function undo(string $sourceId, string $targetId, ?array $conversation, array $moved): void;
}
