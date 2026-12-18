<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Modules\Contacts\Application\ContactProfile;
use Modules\Inbox\Application\ConversationCustomer;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Orders\Application\OrderPresenter;

/**
 * The customer panel beside a chat (#61), in one call: the contact's profile (value, flags, consent, conversations) and
 * their five newest orders.
 */
final class ConversationCustomerController
{
    public const int ORDERS = 5;

    public function __invoke(string $conversation, ContactProfile $profile, OrderPresenter $orders, ConversationCustomer $customer): JsonResponse
    {
        if (! Gate::allows('contacts.contacts.view')) {
            throw Problem::forbidden('missing-permission', 'This needs the contacts.contacts.view permission.');
        }
        $model = Conversation::query()->findOrFail($conversation);
        $contactId = $customer->require($model);
        $withOrders = Gate::allows('orders.orders.view');

        return response()->json(['data' => [
            'contact' => $profile->forId($contactId, $withOrders, Gate::allows('contacts.consent.view')) ?? throw Problem::notFound(),
            'latest_orders' => $withOrders ? $orders->forContact($contactId, self::ORDERS) : null,
        ]]);
    }
}
