<?php

declare(strict_types=1);

namespace Modules\Selling\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Orders\Application\OrderPresenter;
use Modules\Selling\Application\CartMessages;
use Modules\Selling\Application\Carts;
use Modules\Selling\Application\Checkout;
use Modules\Selling\Application\Reorder;
use Modules\Selling\Application\StockAlerts;
use Modules\Selling\Application\StockReplies;
use Modules\Selling\Http\Strict;

/** A conversation's cart, checkout, re-order and stock answers (#214, #216, #218, #219, #199). */
final class CartController
{
    public function show(string $conversation, Carts $carts): JsonResponse
    {
        $carts->contactOf($conversation);
        $cart = $carts->open($conversation);

        return response()->json(['data' => $cart === null ? null : $carts->price($cart)]);
    }

    public function add(Request $request, string $conversation, Carts $carts): JsonResponse
    {
        $carts->contactOf($conversation);
        $data = Strict::validate($request, [
            'product_id' => ['required', 'uuid'],
            'variant_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:'.Carts::MAX_QUANTITY],
        ]);
        $cart = $carts->add($conversation, (string) $data['product_id'], is_string($data['variant_id'] ?? null) ? $data['variant_id'] : null, (int) ($data['quantity'] ?? 1), 'agent', Strict::actor($request));

        return response()->json(['data' => $carts->price($cart)]);
    }

    public function setQuantity(Request $request, string $conversation, string $line, Carts $carts): JsonResponse
    {
        $carts->contactOf($conversation);
        $data = Strict::validate($request, ['quantity' => ['required', 'integer', 'min:0', 'max:'.Carts::MAX_QUANTITY]]);

        return response()->json(['data' => $carts->price($carts->setQuantity($conversation, $line, (int) $data['quantity']))]);
    }

    public function update(Request $request, string $conversation, Carts $carts): JsonResponse
    {
        $carts->contactOf($conversation);
        $data = Strict::validate($request, Carts::detailRules());

        return response()->json(['data' => $carts->price($carts->details($conversation, $data, Strict::actor($request)))]);
    }

    public function destroy(string $conversation, Carts $carts): Response
    {
        $carts->contactOf($conversation);
        $carts->abandon($conversation);

        return response()->noContent();
    }

    public function checkout(Request $request, string $conversation, Carts $carts, Checkout $checkout, OrderPresenter $orders): JsonResponse
    {
        $carts->contactOf($conversation);
        $data = Strict::validate($request, ['send_receipt' => ['sometimes', 'boolean']]);
        $cart = $carts->open($conversation) ?? throw Problem::notFound('cart-not-found', 'This conversation has no open cart.');
        $result = $checkout->checkout($cart->id, Strict::actor($request), array_key_exists('send_receipt', $data) ? (bool) $data['send_receipt'] : null);

        return response()->json(['data' => ['order' => $orders->byId($result['order_id']), 'cart' => $result['summary']]], 201);
    }

    public function send(Request $request, string $conversation, Carts $carts, CartMessages $messages): JsonResponse
    {
        $carts->contactOf($conversation);
        Strict::validate($request, []);
        $sent = $messages->sendSummary($conversation, Strict::actor($request));

        return response()->json(['data' => ['message_ids' => $sent['message_ids'], 'cart' => $sent['summary']]], 202);
    }

    public function checkoutLink(Request $request, string $conversation, Carts $carts, CartMessages $messages): JsonResponse
    {
        $carts->contactOf($conversation);
        $data = Strict::validate($request, ['send' => ['sometimes', 'boolean']]);
        $link = $messages->checkoutLink($conversation, (bool) ($data['send'] ?? false), Strict::actor($request));

        return response()->json(['data' => $link]);
    }

    public function reorderPreview(Request $request, string $conversation, Carts $carts, Reorder $reorder): JsonResponse
    {
        $carts->contactOf($conversation);
        $request->validate(['order_id' => ['sometimes', 'uuid']]);

        return response()->json(['data' => $reorder->preview($conversation, $request->filled('order_id') ? $request->string('order_id')->toString() : null)]);
    }

    public function reorder(Request $request, string $conversation, Carts $carts, Reorder $reorder): JsonResponse
    {
        $carts->contactOf($conversation);
        $data = Strict::validate($request, ['order_id' => ['sometimes', 'nullable', 'uuid'], 'replace' => ['sometimes', 'boolean'], 'send' => ['sometimes', 'boolean']]);
        $result = $reorder->start($conversation, is_string($data['order_id'] ?? null) ? $data['order_id'] : null, (bool) ($data['replace'] ?? false), (bool) ($data['send'] ?? false), Strict::actor($request));

        return response()->json(['data' => ['cart' => $result['summary'], 'skipped' => $result['skipped'], 'message_ids' => $result['message_ids']]], 201);
    }

    public function stockReply(Request $request, string $conversation, Carts $carts, StockReplies $replies): JsonResponse
    {
        $carts->contactOf($conversation);
        $data = Strict::validate($request, ['product_id' => ['required', 'uuid'], 'variant_id' => ['sometimes', 'nullable', 'string', 'max:64']]);

        return response()->json(['data' => $replies->reply($conversation, (string) $data['product_id'], is_string($data['variant_id'] ?? null) ? $data['variant_id'] : null, Strict::actor($request))], 202);
    }

    public function subscribe(Request $request, string $conversation, Carts $carts, StockAlerts $alerts): JsonResponse
    {
        $contact = $carts->contactOf($conversation);
        $data = Strict::validate($request, [
            'product_id' => ['required', 'uuid'],
            'variant_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            // the agent confirms the customer asked to be told (their consent)
            'customer_asked' => ['required', 'accepted'],
        ]);
        $alert = $alerts->subscribe($contact, (string) $data['product_id'], is_string($data['variant_id'] ?? null) ? $data['variant_id'] : null, 'agent', Strict::actor($request));

        return response()->json(['data' => StockAlerts::present($alert)], 201);
    }
}
