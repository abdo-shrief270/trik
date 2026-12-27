<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

/**
 * A job that says itself which workspace it belongs to (QueueTenancy writes it into the payload), so it can be queued without
 * opening the workspace first: opening and closing one tells the database twice, for a request that has nothing to ask there.
 */
interface CarriesWorkspace
{
    public function workspaceId(): string;
}
