<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

/** A workspace deletion request's life (#427): requested → scheduled (approved, 24 h) → done; or cancelled before done. */
enum DeletionStatus: string
{
    case Requested = 'requested';
    case Scheduled = 'scheduled';
    case Cancelled = 'cancelled';
    case Done = 'done';

    public function open(): bool
    {
        return $this === self::Requested || $this === self::Scheduled;
    }
}
