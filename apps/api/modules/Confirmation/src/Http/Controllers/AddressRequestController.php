<?php

declare(strict_types=1);

namespace Modules\Confirmation\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Confirmation\Application\AddressCapture;
use Modules\Orders\Application\OrderReader;

/** "Ask for the address" from the inbox (#108), and where the latest request stands. */
final class AddressRequestController
{
    public function show(string $order, OrderReader $orders, AddressCapture $capture): JsonResponse
    {
        if ($orders->find($order) === null) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $capture->latest($order)?->toApi()]);
    }

    public function store(Request $request, string $order, AddressCapture $capture): JsonResponse
    {
        $actor = $request->user()?->getAuthIdentifier();
        [$addressRequest, $created] = $capture->requestByAgent($order, is_string($actor) ? $actor : null);

        return response()->json(['data' => $addressRequest->toApi()], $created ? 201 : 200);
    }
}
