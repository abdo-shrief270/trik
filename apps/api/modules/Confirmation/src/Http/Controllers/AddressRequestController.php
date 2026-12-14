<?php

declare(strict_types=1);

namespace Modules\Confirmation\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Modules\Confirmation\Application\AddressCapture;
use Modules\Orders\Application\OrderReader;
use Modules\WhatsApp\Application\TemplateSendLimit;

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

    /** A message to the customer from a person: needs `inbox.conversations.reply` too, and a template counts against `template-sends`. */
    public function store(Request $request, string $order, AddressCapture $capture, TemplateSendLimit $limit): JsonResponse
    {
        Gate::authorize('inbox.conversations.reply'); // it writes to the customer, as a reply from the inbox does
        $actor = $request->user()?->getAuthIdentifier();
        [$addressRequest, $created] = $capture->requestByAgent($order, is_string($actor) ? $actor : null, fn () => $limit->hit($request));

        return response()->json(['data' => $addressRequest->toApi()], $created ? 201 : 200);
    }
}
