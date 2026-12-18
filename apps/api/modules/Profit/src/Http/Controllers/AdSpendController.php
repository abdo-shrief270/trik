<?php

declare(strict_types=1);

namespace Modules\Profit\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Profit\Application\AdSpend;
use Modules\Profit\Domain\AdPlatform;

/** Daily ad spend (#222): the list, and the CSV import. */
final class AdSpendController
{
    public function index(Request $request, AdSpend $spend): JsonResponse
    {
        $in = $request->validate([
            'from' => ['sometimes', ...Input::DAY],
            'to' => ['sometimes', ...Input::DAY],
            'platform' => ['sometimes', 'string', Rule::in(AdPlatform::values())],
        ]);

        return $spend->page($request, isset($in['from']) ? (string) $in['from'] : null, isset($in['to']) ? (string) $in['to'] : null, isset($in['platform']) ? (string) $in['platform'] : null);
    }

    public function import(Request $request, AdSpend $spend, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate([
            'platform' => ['sometimes', 'nullable', 'string', Rule::in(AdPlatform::values())],
            'currency' => ['sometimes', 'nullable', ...Input::CURRENCY],
        ]);
        $contents = Input::csv($request);
        $platform = isset($in['platform']) ? AdPlatform::from((string) $in['platform']) : null;

        return response()->json(['data' => $spend->import($tenant->require(), $contents, $platform, isset($in['currency']) ? (string) $in['currency'] : null)]);
    }
}
