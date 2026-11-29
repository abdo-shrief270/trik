<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use Illuminate\Support\Str;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Platform\Infrastructure\Models\LabEnvironment;

/**
 * One second's worth of load-run deliveries (#439), signed like the real senders. Unlike single runs they are not
 * stored one by one: at hundreds per second, rows per request would become what's measured.
 *
 *  - text:     a customer message from one of many lab customers (new conversations, the inbox path);
 *  - statuses: delivery statuses for message ids Trik never sent (the most common webhook; stored, parsed, dropped);
 *  - orders:   Shopify COD orders (the heaviest path: import, then a confirmation template through the lab provider).
 */
final class LoadPayloads
{
    /**
     * @param  array{text: int, statuses: int, orders: int}  $mix  percentages
     * @return list<array{path: string, headers: array<string, string>, body: string}>
     */
    public static function second(LabEnvironment $env, int $rate, array $mix, int $second): array
    {
        $secrets = $env->secrets;
        $total = max(1, $mix['text'] + $mix['statuses'] + $mix['orders']);
        $out = [];

        for ($i = 0; $i < $rate; $i++) {
            // spread the mix evenly inside each second, the same way every second
            $slot = intdiv($i * $total, $rate); // 0 .. total-1
            $kind = $slot < $mix['text'] ? 'text' : ($slot < $mix['text'] + $mix['statuses'] ? 'statuses' : 'orders');
            $out[] = $kind === 'orders' ? self::order($secrets['shopify_domain'], $second, $i) : self::whatsapp($secrets, $kind, $second, $i);
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $secrets
     * @return array{path: string, headers: array<string, string>, body: string}
     */
    private static function whatsapp(array $secrets, string $kind, int $second, int $i): array
    {
        $ts = (string) now()->getTimestamp();
        $customer = '20100'.str_pad((string) (($second * 1000 + $i) % 10_000_000), 7, '0', STR_PAD_LEFT);
        $id = 'wamid.LOAD'.Str::upper(Str::random(24));
        $value = $kind === 'text'
            ? ['contacts' => [['profile' => ['name' => 'Load '.$i], 'wa_id' => $customer]], 'messages' => [['from' => $customer, 'id' => $id, 'timestamp' => $ts, 'type' => 'text', 'text' => ['body' => 'Load test message '.$second.'-'.$i]]]]
            : ['statuses' => [['id' => $id, 'status' => 'delivered', 'timestamp' => $ts, 'recipient_id' => $customer, 'pricing' => ['billable' => true, 'category' => 'utility']]]];

        return [
            'path' => '/webhooks/whatsapp/lab/'.$secrets['number_id'],
            'headers' => ['Content-Type' => 'application/json', 'X-Trik-Webhook-Secret' => $secrets['number_secret']],
            'body' => (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'lab-waba', 'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '201005550000', 'phone_number_id' => 'lab'], ...$value,
            ]]]]]], JSON_UNESCAPED_UNICODE),
        ];
    }

    /** @return array{path: string, headers: array<string, string>, body: string} */
    private static function order(string $shop, int $second, int $i): array
    {
        $id = 7_000_000_000_000 + $second * 10_000 + $i;
        $now = now()->toIso8601String();
        $body = (string) json_encode([
            'id' => $id, 'name' => '#LD'.$second.'-'.$i, 'created_at' => $now, 'updated_at' => $now, 'currency' => 'EGP',
            'financial_status' => 'pending', 'payment_gateway_names' => ['Cash on Delivery (COD)'], 'total_price' => '450.00', 'current_total_price' => '450.00',
            'customer' => ['id' => $id, 'first_name' => 'Load', 'last_name' => (string) $i],
            'shipping_address' => ['name' => 'Load '.$i, 'phone' => '0100'.str_pad((string) (($second * 1000 + $i) % 10_000_000), 7, '0', STR_PAD_LEFT), 'address1' => '12 Tahrir St', 'city' => 'Dokki', 'province' => 'Giza', 'country_code' => 'EG'],
            'line_items' => [['id' => $id + 1, 'title' => 'Load item', 'quantity' => 1, 'current_quantity' => 1, 'price' => '450.00']],
        ], JSON_UNESCAPED_UNICODE);

        return [
            'path' => '/webhooks/shopify',
            'headers' => [
                'Content-Type' => 'application/json', 'X-Shopify-Topic' => 'orders/create', 'X-Shopify-Shop-Domain' => $shop,
                'X-Shopify-Webhook-Id' => (string) Str::uuid(),
                'X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $body, ShopifyInstall::labSecret(), true)),
            ],
            'body' => $body,
        ];
    }
}
