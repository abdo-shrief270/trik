<?php

declare(strict_types=1);

namespace Modules\Campaigns\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Channels\Application\ClickToChatResults;

/** Who clicked a campaign's personal tracked links (#128), from the Channels module's reader. */
final class CampaignClicksController
{
    public function __invoke(Request $request, string $campaign, ClickToChatResults $results): JsonResponse
    {
        return $results->clicks(Campaign::query()->findOrFail($campaign)->id, $request);
    }
}
