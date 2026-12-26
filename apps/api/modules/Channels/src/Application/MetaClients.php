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

    /**
     * Whether Trik's Meta app is set up here for Instagram and Messenger: its id and secret, the login configuration and the
     * address it returns to, and the webhook's verify token (without it Meta delivers no message). Meta's own approval of the
     * permissions is not something the server can read.
     */
    public static function ready(): bool
    {
        if (config('channels.meta.client') === 'fake') {
            return false;
        }
        foreach (['app_id', 'app_secret', 'login_config_id', 'redirect_uri', 'webhook_verify_token'] as $key) {
            if ((string) config("channels.meta.{$key}") === '') {
                return false;
            }
        }

        return true;
    }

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
