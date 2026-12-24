<?php

declare(strict_types=1);

namespace Modules\StorePages\Application;

use App\Support\Commerce\StoreCaller;
use App\Support\Http\Problem;
use Illuminate\Http\Request;
use Modules\Commerce\Application\StorePages\ConnectedStore;
use Modules\Commerce\Application\StorePages\ConnectedStores;
use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Confirmation\Application\SettingsWriter;
use Modules\Orders\Application\StoreOrders;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Application\SendTestMessage;
use Modules\Workspaces\Application\AuditLog;

/** The two messages somebody inside the store can make Trik send, each limited and in the workspace's audit log. */
final class StoreWrites
{
    public function __construct(
        private readonly StoreOrders $orders,
        private readonly ConnectedStores $stores,
        private readonly ConfirmationEngine $engine,
        private readonly SettingsWriter $confirmation,
        private readonly NumberDirectory $numbers,
        private readonly SendTestMessage $test,
        private readonly AuditLog $audit,
    ) {}

    /**
     * The confirmation again, by the rules of the board's "Send reminder" (`skipped`: settled, prepaid, confirmations are
     * off, or no number to send from).
     *
     * @return array{result: 'sent'|'started'|'skipped'}
     */
    public function sendAgain(ConnectedStore $store, string $externalId, StoreCaller $caller): array
    {
        $order = $this->orders->find($this->stores->orderKey($store->id, $externalId), $store->orders)
            ?? throw Problem::notFound('order-not-found', 'No order with this id from your store.');
        StoreLimits::hit("send-again:order:{$order->id}", (int) config('store_pages.send_again_per_order_hour', 3), 3600);
        StoreLimits::hit("send-again:store:{$store->id}", (int) config('store_pages.send_again_per_store_hour', 120), 3600);

        $result = $this->engine->remindNow($order->id);
        $this->audit->workspace($caller->workspaceId, 'commerce.page_sent_again', null, null, [...self::who($caller), 'order_id' => $order->id, 'result' => $result]);

        return ['result' => $result];
    }

    /** @return array{message_id: string, status: string, test: bool} */
    public function test(ConnectedStore $store, string $phone, Request $request, StoreCaller $caller): array
    {
        $settings = $this->confirmation->current();
        $number = $this->numbers->standing(is_string($settings['number_id']) ? $settings['number_id'] : null);
        if ($number === null || ! $number['connected']) {
            throw Problem::conflict('whatsapp-not-connected', 'Connect a WhatsApp number in Trik first.');
        }
        StoreLimits::hit("test:{$store->id}", (int) config('store_pages.test_messages_per_store_hour', 5), 3600);

        $sent = $this->test->handle($number['id'], $phone, $request, null, 'phone');
        $this->stores->markTested($store->id);
        $this->audit->workspace($caller->workspaceId, 'commerce.page_test_sent', null, null, [...self::who($caller), 'message_id' => $sent['message_id']]);

        return $sent;
    }

    /**
     * Who did it, for the audit log: no Trik user, so the store, the way in and the platform's own id of the person.
     *
     * @return array{store_id: string, channel: string, actor: array{type: string, id: string, label: string|null}}
     */
    public static function who(StoreCaller $caller): array
    {
        return ['store_id' => $caller->storeId, 'channel' => $caller->channel, 'actor' => $caller->actor];
    }
}
