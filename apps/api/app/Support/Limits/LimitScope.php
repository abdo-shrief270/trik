<?php

declare(strict_types=1);

namespace App\Support\Limits;

/** What a limit is counted per (#424): a workspace, or an organization (all its workspaces). */
enum LimitScope: string
{
    case Workspace = 'workspace';
    case Organization = 'organization';
}
