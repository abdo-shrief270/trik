<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Tenancy\TenantContext;

/**
 * A job's place in a line (InOrder): the line's name, and the place itself, compared as text (ids are UUIDv7, so an
 * earlier message sorts first). `$hold`: how long the first in line may keep the others waiting once it stops moving.
 */
final readonly class Turn
{
    /** What answers a customer's message: another try comes within 5 and 35 seconds. */
    public const int HOLD_REACTION = 60;

    /**
     * @param  bool  $exact  the place is the job's own name: a second job with it takes the same place, not one behind
     */
    public function __construct(public string $lane, public string $place, public int $hold = self::HOLD_REACTION, public bool $exact = false) {}

    /**
     * The line of everything one customer's messages set off, in the order they wrote. Null (no line) for a job queued
     * by the release before, which doesn't know its message or its customer, and outside a workspace.
     */
    public static function customer(?string $phone, ?string $messageId): ?self
    {
        $workspace = app(TenantContext::class)->id();

        return $phone === null || $phone === '' || $messageId === null || $workspace === null ? null
            : new self("customer:{$workspace}:{$phone}", $messageId);
    }
}
