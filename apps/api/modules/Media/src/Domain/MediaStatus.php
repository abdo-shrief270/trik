<?php

declare(strict_types=1);

namespace Modules\Media\Domain;

/**
 * pending → clean (shown and sent) or infected (quarantined: never served, deleted after the quarantine period);
 * failed when the scanner could not check it after every retry (never served); deleted when retention removed the bytes.
 */
enum MediaStatus: string
{
    case Pending = 'pending';
    case Clean = 'clean';
    case Infected = 'infected';
    case Failed = 'failed';
    case Deleted = 'deleted';

    public function servable(): bool
    {
        return $this === self::Clean;
    }
}
