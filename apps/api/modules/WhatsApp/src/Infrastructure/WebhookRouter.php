<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Modules\WhatsApp\Domain\Provider;

/**
 * Finds which workspace a webhook belongs to before any workspace is active.
 *
 * Uses two narrow SECURITY DEFINER functions (see the WhatsApp migration) that return only
 * the workspace id and provider, so the app role never needs to read numbers across workspaces.
 */
final class WebhookRouter
{
    public function __construct(private readonly ShardRouter $router) {}

    /** @return array{workspace_id: string, provider: Provider}|null */
    public function byNumberId(string $numberId): ?array
    {
        if (! Str::isUuid($numberId)) {
            return null;
        }

        $row = $this->router->first("whatsapp.number:{$numberId}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, provider from whatsapp_webhook_route(?)', [$numberId]));

        return $row === null ? null : ['workspace_id' => (string) $row->workspace_id, 'provider' => Provider::from((string) $row->provider)];
    }

    /**
     * Account-level webhooks (#52, #54): each workspace with an active number on this WABA (its first such number), on
     * every shard.
     *
     * @return list<array{workspace_id: string, number_id: string}>
     */
    public function byWaba(Provider $provider, string $wabaId): array
    {
        return array_map(
            fn (mixed $row): array => ['workspace_id' => (string) $row->workspace_id, 'number_id' => (string) $row->number_id],
            $this->router->all(fn (Connection $db): array => $db->select('select workspace_id, number_id from whatsapp_webhook_route_waba(?, ?)', [$provider->value, $wabaId])),
        );
    }

    /** @return array{workspace_id: string, number_id: string}|null */
    public function byExternalId(Provider $provider, string $externalId): ?array
    {
        $row = $this->router->first("whatsapp.external:{$provider->value}:{$externalId}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, number_id from whatsapp_webhook_route_external(?, ?)', [$provider->value, $externalId]));

        return $row === null ? null : ['workspace_id' => (string) $row->workspace_id, 'number_id' => (string) $row->number_id];
    }
}
