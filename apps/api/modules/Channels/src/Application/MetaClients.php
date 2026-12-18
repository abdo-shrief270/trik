<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use Modules\Channels\Application\Contracts\MetaMessagingClient;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Infrastructure\Meta\FakeMetaMessaging;
use Modules\Channels\Infrastructure\Meta\GraphMetaMessaging;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * The Meta client for a workspace. System Lab (sandbox) workspaces always get the fake one: they never call Meta,
 * whatever the configuration says (ADR 0014). Production refuses the fake client (a misconfiguration would otherwise
 * pretend messages went out).
 */
final class MetaClients
{
    public function __construct(private readonly SandboxWorkspaces $sandbox) {}

    public function for(string $workspaceId): MetaMessagingClient
    {
        if ($this->sandbox->is($workspaceId)) {
            return app(FakeMetaMessaging::class);
        }
        if (config('channels.meta.client') === 'fake') {
            if (app()->environment('production')) {
                throw new MetaRequestFailed('The fake Meta client is not allowed in production.', 'meta-not-configured');
            }

            return app(FakeMetaMessaging::class);
        }

        return app(GraphMetaMessaging::class);
    }
}
