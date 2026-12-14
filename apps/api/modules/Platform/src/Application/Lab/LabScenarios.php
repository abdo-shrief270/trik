<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Commerce\Application\LabStores;
use Modules\Platform\Domain\LabScenario;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\WhatsApp\Application\LabNumbers;

/**
 * Builds each scenario's webhook exactly as its sender would (ADR 0014 §2): the Cloud API envelope for WhatsApp
 * (Meta, 360dialog, BEON-style BSPs), Shopify's order JSON and headers, EasyOrders' order and status events.
 * Follow-up scenarios ("the last order changed") use what the environment sent before (`state`).
 */
final class LabScenarios
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly LabNumbers $numbers,
        private readonly LabStores $stores,
    ) {}

    public function build(LabScenario $scenario, LabEnvironment $env): LabDelivery
    {
        return $this->tenant->run($env->workspace_id, fn (): LabDelivery => match ($scenario->source()) {
            'whatsapp' => $this->whatsapp($scenario, $env),
            'shopify' => $this->shopify($scenario, $env),
            default => $this->easyOrders($scenario, $env),
        });
    }

    private function whatsapp(LabScenario $scenario, LabEnvironment $env): LabDelivery
    {
        $customer = self::customer($env);
        $last = null;
        if ($scenario->needsOutbound()) {
            $last = $this->numbers->lastOutbound($env->secrets['number_id'], now()->subDays(30));
            if ($last === null) {
                throw new LabNotReady('No message was sent from the lab number yet: reply to the lab customer in the seller app, or run a store order first.');
            }
        }

        $id = 'wamid.LAB'.Str::upper(Str::random(28));
        $ts = (string) now()->getTimestamp();
        $msg = fn (string $type, array $body, array $extra = []): array => ['from' => $customer, 'id' => $id, 'timestamp' => $ts, 'type' => $type, $type => $body, ...$extra];
        $contacts = [['profile' => ['name' => 'منى عادل'], 'wa_id' => $customer]];

        $value = match ($scenario) {
            LabScenario::WhatsAppTextArabic => ['contacts' => $contacts, 'messages' => [$msg('text', ['body' => 'السلام عليكم، عايزة أعرف الأوردر هيوصل إمتى؟'])]],
            LabScenario::WhatsAppTextEnglish => ['contacts' => $contacts, 'messages' => [$msg('text', ['body' => 'Hi, when will my order arrive?'])]],
            // a stop word (Contacts\Domain\StopWords): the customer's marketing and utility consent are revoked, with no reply (#127)
            LabScenario::WhatsAppStopWord => ['contacts' => $contacts, 'messages' => [$msg('text', ['body' => 'إيقاف'])]],
            LabScenario::WhatsAppImage => ['contacts' => $contacts, 'messages' => [$msg('image', ['id' => 'lab-media-'.Str::lower(Str::random(12)), 'mime_type' => 'image/jpeg', 'sha256' => hash('sha256', $id), 'caption' => 'ده العنوان بالظبط'])]],
            LabScenario::WhatsAppLocation => ['contacts' => $contacts, 'messages' => [$msg('location', ['latitude' => 30.0384, 'longitude' => 31.2105, 'name' => 'الدقي', 'address' => '12 شارع التحرير، الدقي، الجيزة'])]],
            LabScenario::WhatsAppVoiceNote => ['contacts' => $contacts, 'messages' => [$msg('audio', ['id' => 'lab-media-'.Str::lower(Str::random(12)), 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true])]],
            LabScenario::WhatsAppButtonConfirm, LabScenario::WhatsAppButtonChange, LabScenario::WhatsAppButtonChangeItems => ['contacts' => [['profile' => ['name' => 'منى عادل'], 'wa_id' => $last['contact_phone'] ?? $customer]], 'messages' => [
                self::tap($last ?? [], $id, $ts, $customer, match ($scenario) {
                    LabScenario::WhatsAppButtonChange => 'change',
                    LabScenario::WhatsAppButtonChangeItems => 'change_items',
                    default => 'confirm',
                }),
            ]],
            LabScenario::WhatsAppReaction => ['contacts' => [['profile' => ['name' => 'منى عادل'], 'wa_id' => $last['contact_phone'] ?? $customer]], 'messages' => [[
                'from' => $last['contact_phone'] ?? $customer, 'id' => $id, 'timestamp' => $ts, 'type' => 'reaction',
                'reaction' => ['message_id' => $last['provider_message_id'] ?? '', 'emoji' => '👍'],
            ]]],
            default => ['statuses' => [self::status($scenario, (string) ($last['provider_message_id'] ?? ''), (string) ($last['contact_phone'] ?? $customer), $ts)]],
        };

        $kind = $scenario->kind();
        $refId = $kind === 'status' ? (string) ($last['provider_message_id'] ?? '') : $id;

        return new LabDelivery(
            path: '/webhooks/whatsapp/lab/{number}',
            headers: ['Content-Type' => 'application/json'],
            body: self::json([
                'object' => 'whatsapp_business_account',
                'entry' => [['id' => 'lab-waba', 'changes' => [['field' => 'messages', 'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['display_phone_number' => '201005550000', 'phone_number_id' => 'lab'],
                    ...$value,
                ]]]]],
            ]),
            signing: 'whatsapp',
            refs: array_filter([
                'number_id' => $env->secrets['number_id'],
                'message_id' => $refId,
                'contact' => $kind === 'status' ? null : ($last['contact_phone'] ?? $customer),
                'expect_status' => $kind === 'status' ? self::statusName($scenario) : null,
            ]),
        );
    }

    /**
     * The customer tapping a button ("Confirm", "Change"). On a template, WhatsApp sends a `button` message echoing the
     * payload Trik set on the button (`trik:c1:<action>:<run>`); on an interactive message, a `button_reply` with the
     * button's id (the same payload, e.g. the change menu's `trik:c1:change_items:<run>`).
     *
     * @param  array{provider_message_id?: string, contact_phone?: string, payloads?: list<string>}  $last
     * @return array<string, mixed>
     */
    private static function tap(array $last, string $id, string $ts, string $customer, string $action): array
    {
        $payload = collect($last['payloads'] ?? [])->first(fn (string $p): bool => str_contains($p, ":{$action}:"));
        $title = match ($action) {
            'change' => 'تعديل',
            'change_items' => 'المنتجات',
            default => 'تأكيد',
        };
        $base = ['from' => $last['contact_phone'] ?? $customer, 'id' => $id, 'timestamp' => $ts, 'context' => ['from' => '201005550000', 'id' => $last['provider_message_id'] ?? '']];

        return $payload !== null
            ? [...$base, 'type' => 'button', 'button' => ['payload' => $payload, 'text' => $title]]
            : [...$base, 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $action, 'title' => $title]]];
    }

    /** @return array<string, mixed> */
    private static function status(LabScenario $scenario, string $messageId, string $recipient, string $ts): array
    {
        $status = self::statusName($scenario);

        return array_filter([
            'id' => $messageId,
            'status' => $status,
            'timestamp' => $ts,
            'recipient_id' => $recipient,
            'conversation' => ['id' => 'lab-conv-'.substr(hash('sha256', $messageId), 0, 16), 'origin' => ['type' => 'utility']],
            'pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility'],
            'errors' => $status === 'failed' ? [[
                'code' => 131026, 'title' => 'Message undeliverable',
                'message' => 'Message undeliverable', 'error_data' => ['details' => 'The recipient is not a WhatsApp user or hasn\'t accepted the latest terms.'],
            ]] : null,
        ]);
    }

    private static function statusName(LabScenario $scenario): string
    {
        return match ($scenario) {
            LabScenario::WhatsAppStatusRead => 'read',
            LabScenario::WhatsAppStatusFailed => 'failed',
            default => 'delivered',
        };
    }

    private function shopify(LabScenario $scenario, LabEnvironment $env): LabDelivery
    {
        $domain = $env->secrets['shopify_domain'];
        $state = $env->state;
        $previous = is_array($state['shopify_order'] ?? null) ? $state['shopify_order'] : null;

        if ($scenario === LabScenario::ShopifyDataRequest) {
            $customer = self::customer($env);

            return new LabDelivery(
                path: '/webhooks/shopify/compliance',
                headers: self::shopifyHeaders('customers/data_request', $domain),
                body: self::json([
                    'shop_id' => 90000001, 'shop_domain' => $domain,
                    'orders_requested' => $previous !== null ? [$previous['id']] : [],
                    'customer' => ['id' => 7100, 'email' => 'lab-customer@example.com', 'phone' => '+'.$customer],
                    'data_request' => ['id' => random_int(1000, 999999)],
                ]),
                signing: 'shopify',
                refs: ['store_id' => $env->secrets['shopify_store_id']],
            );
        }

        if ($scenario !== LabScenario::ShopifyOrderCreated && $previous === null) {
            throw new LabNotReady('No Shopify order was sent from this environment yet: run "Shopify: new COD order" first.');
        }

        $order = $scenario === LabScenario::ShopifyOrderCreated ? self::shopifyOrder($env) : $previous;
        $topic = match ($scenario) {
            LabScenario::ShopifyOrderUpdated => 'orders/updated',
            LabScenario::ShopifyOrderCancelled => 'orders/cancelled',
            default => 'orders/create',
        };
        $order['updated_at'] = self::later($previous['updated_at'] ?? null);
        if ($scenario === LabScenario::ShopifyOrderUpdated) {
            $order['shipping_address']['address2'] = 'الدور الرابع، شقة 12';
            $order['note'] = 'غيرت الدور';
        }
        if ($scenario === LabScenario::ShopifyOrderCancelled) {
            $order['cancelled_at'] = now()->toIso8601String();
            $order['cancel_reason'] = 'customer';
        }

        $headers = self::shopifyHeaders($topic, $domain);
        $env->state = [...$state, 'shopify_order' => $order];
        $env->save();

        return new LabDelivery(
            path: '/webhooks/shopify',
            headers: $headers,
            body: self::json($order),
            signing: 'shopify',
            refs: [
                'store_id' => $env->secrets['shopify_store_id'],
                'delivery_id' => $headers['X-Shopify-Webhook-Id'],
                'source' => 'shopify',
                'external_id' => (string) $order['id'],
                'expect_status' => $scenario === LabScenario::ShopifyOrderCancelled ? 'cancelled' : '',
            ],
        );
    }

    /** @return array<string, string> */
    private static function shopifyHeaders(string $topic, string $domain): array
    {
        return [
            'Content-Type' => 'application/json',
            'X-Shopify-Topic' => $topic,
            'X-Shopify-Shop-Domain' => $domain,
            'X-Shopify-Webhook-Id' => (string) Str::uuid(),
            'X-Shopify-Event-Id' => (string) Str::uuid(),
            'X-Shopify-API-Version' => (string) config('commerce.shopify.api_version'),
            'X-Shopify-Triggered-At' => now()->toIso8601ZuluString('microsecond'),
        ];
    }

    /** @return array<string, mixed> a COD order as Shopify sends it (the fields Trik reads, and the usual noise) */
    private static function shopifyOrder(LabEnvironment $env): array
    {
        $id = random_int(5_000_000_000_000, 5_999_999_999_999);
        $local = '0'.substr(self::customer($env), 2);
        $now = now()->toIso8601String();

        return [
            'id' => $id,
            'admin_graphql_api_id' => "gid://shopify/Order/{$id}",
            'name' => '#L'.random_int(1000, 9999),
            'order_number' => random_int(1000, 9999),
            'email' => 'lab-customer@example.com',
            'phone' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'processed_at' => $now,
            'cancelled_at' => null,
            'closed_at' => null,
            'currency' => 'EGP',
            'presentment_currency' => 'EGP',
            'financial_status' => 'pending',
            'fulfillment_status' => null,
            'payment_gateway_names' => ['Cash on Delivery (COD)'],
            'test' => false,
            'source_name' => 'web',
            'tags' => 'trik-lab',
            'note' => 'اتصل قبل ما تيجي',
            'total_price' => '1460.00',
            'current_total_price' => '1460.00',
            'subtotal_price' => '1500.00',
            'total_discounts' => '100.00',
            'current_total_discounts' => '100.00',
            'total_tax' => '0.00',
            'total_shipping_price_set' => ['shop_money' => ['amount' => '60.00', 'currency_code' => 'EGP'], 'presentment_money' => ['amount' => '60.00', 'currency_code' => 'EGP']],
            'customer' => ['id' => 7100, 'first_name' => 'منى', 'last_name' => 'عادل', 'phone' => null, 'email' => 'lab-customer@example.com'],
            'billing_address' => ['name' => 'منى عادل', 'phone' => null],
            'shipping_address' => [
                'name' => 'منى عادل', 'first_name' => 'منى', 'last_name' => 'عادل', 'phone' => $local,
                'address1' => '12 شارع التحرير', 'address2' => 'الدور التالت، شقة 7', 'city' => 'الدقي',
                'province' => 'Giza', 'province_code' => 'GZ', 'country' => 'Egypt', 'country_code' => 'EG', 'zip' => null,
            ],
            'line_items' => [
                ['id' => $id + 1, 'title' => 'فستان صيفي', 'variant_title' => 'M / أزرق', 'sku' => 'DRS-01', 'quantity' => 2, 'current_quantity' => 2, 'price' => '450.00'],
                ['id' => $id + 2, 'title' => 'حزام جلد', 'variant_title' => null, 'sku' => 'BLT-02', 'quantity' => 1, 'current_quantity' => 1, 'price' => '600.00'],
            ],
            'shipping_lines' => [['title' => 'Standard', 'price' => '60.00']],
            'fulfillments' => [],
            'refunds' => [],
        ];
    }

    private function easyOrders(LabScenario $scenario, LabEnvironment $env): LabDelivery
    {
        $storeId = $env->secrets['easyorders_store_id'];
        $state = $env->state;
        $previous = is_array($state['easyorders_order'] ?? null) ? $state['easyorders_order'] : null;

        if ($scenario === LabScenario::EasyOrdersStatusUpdate) {
            if ($previous === null) {
                throw new LabNotReady('No EasyOrders order was sent from this environment yet: run "EasyOrders: new COD order" first.');
            }
            $old = (string) $previous['status'];
            $order = [...$previous, 'status' => 'confirmed', 'updated_at' => self::later($previous['updated_at'] ?? null)];
            $body = ['event_type' => 'order-status-update', 'order_id' => $order['id'], 'old_status' => $old, 'new_status' => 'confirmed'];
        } else {
            $order = self::easyOrdersOrder($env);
            $body = $order;
        }

        // Trik fetches the order after the webhook: the lab store answers with this one
        $this->stores->putEasyOrdersOrder($storeId, $order);
        $env->state = [...$state, 'easyorders_order' => $order];
        $env->save();
        $json = self::json($body);

        return new LabDelivery(
            path: '/webhooks/easyorders/{hook}',
            headers: ['Content-Type' => 'application/json'],
            body: $json,
            signing: 'easyorders',
            refs: [
                'store_id' => $storeId,
                'delivery_id' => hash('sha256', $json), // EasyOrders sends no delivery id
                'source' => 'easyorders',
                'external_id' => (string) $order['id'],
                'expect_status' => '',
            ],
        );
    }

    /** @return array<string, mixed> an order as EasyOrders' API returns it */
    private static function easyOrdersOrder(LabEnvironment $env): array
    {
        $store = $env->secrets['easyorders_store_uuid'];
        $id = (string) Str::uuid();
        $now = now()->toIso8601String();

        return [
            'id' => $id, 'created_at' => $now, 'updated_at' => $now, 'store_id' => $store, 'short_id' => random_int(10, 9999),
            'cost' => 1150, 'shipping_cost' => 50, 'total_cost' => 1200, 'status' => 'pending',
            'full_name' => 'منى عادل', 'phone' => '0'.substr(self::customer($env), 2), 'government' => 'الجيزة',
            'address' => '12 شارع التحرير، الدقي', 'payment_method' => 'cod',
            'cart_items' => [[
                'id' => 'lab-c1', 'product_id' => 'lab-p1', 'variant_id' => 'lab-v1', 'store_id' => $store, 'price' => 450, 'quantity' => 2,
                'product' => ['id' => 'lab-p1', 'store_id' => $store, 'name' => 'فستان صيفي', 'price' => 450, 'sku' => 'DRS-01'],
                'variant' => ['id' => 'lab-v1', 'product_id' => 'lab-p1', 'price' => 450, 'sale_price' => 0, 'quantity' => 9,
                    'variation_props' => [['id' => 'lab-x1', 'variation' => 'size', 'variation_prop' => 'M', 'product_variant_id' => 'lab-v1']]],
            ], [
                'id' => 'lab-c2', 'product_id' => 'lab-p2', 'store_id' => $store, 'price' => 250, 'quantity' => 1,
                'product' => ['id' => 'lab-p2', 'store_id' => $store, 'name' => 'حزام', 'price' => 250, 'sku' => 'BLT-2'],
            ]],
        ];
    }

    /**
     * Always later than the version Trik holds, like the stores' own updates: Trik ignores an update that isn't newer
     * than what it has (outcome "stale"), and two runs can fall in the same second.
     */
    private static function later(mixed $previous): string
    {
        $at = is_string($previous) ? Carbon::parse($previous) : null;

        $next = now()->startOfSecond(); // timestamps travel with whole seconds

        return ($at !== null && $next->lte($at) ? $at->addSecond() : $next)->toIso8601String();
    }

    /** The environment's lab customer, as WhatsApp digits (2010…). */
    private static function customer(LabEnvironment $env): string
    {
        return (string) ($env->state['customer'] ?? '201000000000');
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
