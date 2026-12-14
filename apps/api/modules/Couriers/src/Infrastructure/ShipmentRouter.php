<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure;

use App\Support\Sharding\ShardRouter;
use Illuminate\Database\Connection;

/**
 * Finds a shipment from a courier's webhook, before any workspace is active: couriers_shipment_by_tracking() on each
 * shard (ids only), remembered per tracking number by the ShardRouter.
 */
final class ShipmentRouter
{
    public function __construct(private readonly ShardRouter $router) {}

    /** @return array{workspace_id: string, shipment_id: string}|null */
    public function find(string $provider, string $trackingNumber): ?array
    {
        $row = $this->router->first("couriers.track:{$provider}:{$trackingNumber}", fn (Connection $db): mixed => $db->selectOne(
            'select workspace_id, shipment_id from couriers_shipment_by_tracking(?, ?)', [$provider, $trackingNumber],
        ));
        if ($row === null) {
            return null;
        }
        $r = get_object_vars($row);

        return ['workspace_id' => (string) $r['workspace_id'], 'shipment_id' => (string) $r['shipment_id']];
    }
}
