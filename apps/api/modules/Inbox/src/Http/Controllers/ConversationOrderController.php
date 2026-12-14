<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\ChatOrders;
use Modules\Orders\Application\OrderPresenter;

final class ConversationOrderController
{
    /** The order card (#105): the customer's latest orders with items, totals, address, delivery and next action. */
    public function index(string $conversation, OrderPresenter $presenter): JsonResponse
    {
        return response()->json(['data' => $presenter->forContact(Conversation::query()->findOrFail($conversation)->contact_id)]);
    }

    /** What the "new order" form starts with (#112): the customer's name and phone, and their last good address. */
    public function draft(string $conversation, ChatOrders $orders): JsonResponse
    {
        return response()->json(['data' => $orders->draft(Conversation::query()->findOrFail($conversation)->contact_id)]);
    }

    /** Creates an order for this conversation's customer (#112); name and address default to the draft's. */
    public function store(Request $request, string $conversation, ChatOrders $orders, OrderPresenter $presenter): JsonResponse
    {
        $data = $request->validate(ChatOrders::rules());
        $model = Conversation::query()->findOrFail($conversation);
        $actor = $request->user()?->getAuthIdentifier();
        [$order, $prefilled] = $orders->create($model->id, $model->contact_id, $data, is_string($actor) ? $actor : null);

        return response()->json(['data' => $presenter->one($order), 'meta' => ['prefilled' => $prefilled]], 201);
    }
}
