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
 * Uses narrow SECURITY DEFINER functions (see the WhatsApp migrations) that return only
 * ids and the provider, so the app role never needs to read numbers across workspaces.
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
     * every shard. Trik's own Meta app only: a seller's own app names its numbers itself.
     *
     * @return list<array{workspace_id: string, number_id: string}>
     */
    public function byWaba(string $wabaId): array
    {
        return array_map(
            fn (mixed $row): array => ['workspace_id' => (string) $row->workspace_id, 'number_id' => (string) $row->number_id],
            $this->router->all(fn (Connection $db): array => $db->select('select workspace_id, number_id from whatsapp_webhook_route_trik_waba(?)', [$wabaId])),
        );
    }

    /** @return array{workspace_id: string, number_id: string}|null */
    public function byExternalId(Provider $provider, string $externalId): ?array
    {
        $row = $this->router->first("whatsapp.external:{$provider->value}:{$externalId}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, number_id from whatsapp_webhook_route_external(?, ?)', [$provider->value, $externalId]));

        return $row === null ? null : ['workspace_id' => (string) $row->workspace_id, 'number_id' => (string) $row->number_id];
    }

    /**
     * Trik's own Meta app, one phone number id: as byExternalId(), without a number that receives through its seller's own
     * app.
     *
     * @return array{workspace_id: string, number_id: string}|null
     */
    public function onTrikApp(string $phoneNumberId): ?array
    {
        $row = $this->router->first("whatsapp.external:meta_cloud:{$phoneNumberId}", fn (Connection $db): mixed => $db->selectOne('select workspace_id, number_id from whatsapp_webhook_route_trik_app(?)', [$phoneNumberId]));

        return $row === null ? null : ['workspace_id' => (string) $row->workspace_id, 'number_id' => (string) $row->number_id];
    }

    /**
     * The workspaces that receive a business account's messages through one Meta app (Meta's id of it), on every shard.
     *
     * @return list<string>
     */
    public function workspacesOnApp(string $appId, string $wabaId): array
    {
        return array_map(
            fn (mixed $row): string => (string) $row->workspace_id,
            $this->router->all(fn (Connection $db): array => $db->select('select workspace_id from whatsapp_meta_app_workspaces(?, ?)', [$appId, $wabaId])),
        );
    }

    /** The workspace of a seller's own Meta app that has a connected number on it. */
    public function byMetaApp(string $id): ?string
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $row = $this->router->first("whatsapp.meta-app:{$id}", fn (Connection $db): mixed => $db->selectOne('select workspace_id from whatsapp_webhook_route_meta_app(?)', [$id]));

        return $row === null ? null : (string) $row->workspace_id;
    }
}
