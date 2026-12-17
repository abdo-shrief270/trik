<?php

declare(strict_types=1);

namespace Modules\Orders\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Http\JsonResponse;
use Modules\Orders\Application\OrderTracking;

/**
 * The order-tracking page's data (#289), for anyone holding the order's signed token (the customer, or a widget on the
 * seller's own site: any origin may read it, without cookies). Only what the customer already knows (OrderTracking).
 * Unknown, forged, or switched-off (`developer_api`) answers 404, the same for all. Rate limited per address.
 */
final class TrackingController
{
    public function show(string $token, TenantContext $tenant, OrderTracking $tracking): JsonResponse
    {
        $ids = OrderTracking::read($token);
        if ($ids === null || ! Features::enabled('developer_api', $ids['workspace_id']) || WorkspaceStatus::suspended($ids['workspace_id'])) {
            throw Problem::notFound();
        }
        $store = (string) Catalog::table('workspaces')->where('id', $ids['workspace_id'])->value('name');
        $data = $tenant->run($ids['workspace_id'], fn (): ?array => $tracking->present($ids['order_id'], $store));
        if ($data === null) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $data])->withHeaders([
            'Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'private, max-age=60', 'X-Robots-Tag' => 'noindex',
        ]);
    }
}
