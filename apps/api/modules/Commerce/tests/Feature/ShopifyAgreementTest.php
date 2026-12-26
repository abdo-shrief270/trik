<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Jobs\WriteBackShopifyOrder;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Couriers\Application\Shipments;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderItem;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

require_once dirname(__DIR__).'/ShopifyHelpers.php';
require_once dirname(__DIR__).'/ShopifyOrderFake.php';

const SHOPIFY_SCOPES_WITH_EDITS = 'read_orders,write_orders,write_order_edits,read_products';

/** Runs $fn in the workspace with the order's id, as the team (or the engine) would. */
function onAgreedOrder(callable $fn): mixed
{
    return inWs(test()->ws, fn () => $fn(app(ManageOrder::class), test()->order->id));
}

/** @param list<OrderItemInput> $items */
function agreeItems(array $items, ?int $shipping = null, ?int $discount = null): void
{
    onAgreedOrder(fn (ManageOrder $m, string $id) => $m->editItems($id, $items, $shipping, $discount, null));
}

function agreedOrder(): Order
{
    return inWs(test()->ws, fn (): Order => Order::query()->findOrFail(test()->order->id));
}

/** @return list<array<string, mixed>> the data of the order's timeline entries of this type */
function orderTold(string $type): array
{
    return inWs(test()->ws, fn (): array => DB::table('orders_events')->where('order_id', test()->order->id)->where('type', $type)->orderBy('created_at')->orderBy('id')
        ->pluck('data')->map(fn (string $d): array => json_decode($d, true))->all());
}

function runWriteBack(string $what): void
{
    app(TenantContext::class)->run(test()->ws, fn () => app()->call([new WriteBackShopifyOrder(test()->ws, test()->order->id, $what), 'handle']));
}

beforeEach(function (): void {
    config(['commerce.shopify.client_id' => 'cid', 'commerce.shopify.client_secret' => 'shh', 'trik.features.commerce' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    $this->store = connectedStore($this->ws, scopes: SHOPIFY_SCOPES_WITH_EDITS);

    $this->shop = $shop = new ShopifyOrderFake;
    $shop->lines = [
        '14001' => ['title' => 'فستان صيفي', 'variant' => 'M / أزرق', 'sku' => 'DRS-01-M', 'quantity' => 2, 'price' => 45000],
        '14002' => ['title' => 'حزام جلد', 'variant' => null, 'sku' => null, 'quantity' => 1, 'price' => 60000],
    ];
    $shop->variants = [
        '501' => ['product' => 'فستان صيفي', 'title' => 'M / أزرق', 'sku' => 'DRS-01-M', 'price' => 45000],
        '502' => ['product' => 'فستان صيفي', 'title' => 'L / أزرق', 'sku' => 'DRS-01-L', 'price' => 45000],
        '503' => ['product' => 'حزام جلد', 'title' => 'Default Title', 'sku' => null, 'price' => 60000],
    ];
    Http::fake(fn (Request $r) => $shop->answer($r));

    shopifyHook('orders/create', $shop->webhook())->assertOk();
    $this->order = inWs($this->ws, fn () => Order::query()->sole());
    expect($this->order->total)->toBe(156000);
});

describe('items changed with the customer', function (): void {
    it('puts another size, another quantity and a removed item on the Shopify order, once, and follows Shopify again after', function (): void {
        // two dresses M and a belt become one M, one L and no belt
        agreeItems([new OrderItemInput('فستان صيفي', 1, 45000, 'DRS-01-M', 'M / أزرق'), new OrderItemInput('فستان صيفي', 1, 45000, 'DRS-01-L', 'L/أزرق')]);

        expect($this->shop->ops())->toBe(['orderEditBegin', 'orderEditSetQuantity', 'orderEditSetQuantity', 'productVariants', 'orderEditAddVariant', 'orderEditCommit'])
            ->and(array_column($this->shop->lines, 'quantity', 'variant'))->toBe(['M / أزرق' => 1, 'L / أزرق' => 1])
            ->and($this->shop->total())->toBe(96000)
            ->and(orderTold('store_updated'))->toEqual([['store' => 'shopify', 'what' => ['items']]])
            ->and(agreedOrder()->items_synced_at)->not->toBeNull()->and(agreedOrder()->items_base)->toBeNull();

        // Shopify's own webhook of the edit comes back: imported (the store's line ids), never written again
        $sent = count($this->shop->calls);
        $this->shop->updatedAt = now()->addSecond()->toIso8601String();
        shopifyHook('orders/updated', $this->shop->webhook())->assertOk();
        expect(count($this->shop->calls))->toBe($sent)
            ->and(agreedOrder()->total)->toBe(96000)->and(agreedOrder()->cod_amount)->toBe(96000)
            ->and(inWs($this->ws, fn () => OrderItem::query()->where('order_id', $this->order->id)->orderBy('position')->pluck('external_id')->all()))->toBe(['14001', '900']);

        // the seller changes a quantity in Shopify later: Trik follows, as before any change
        $this->shop->lines['14001']['quantity'] = 3;
        $this->shop->updatedAt = now()->addSeconds(2)->toIso8601String();
        shopifyHook('orders/updated', $this->shop->webhook())->assertOk();
        expect(agreedOrder()->total)->toBe(186000);
    });

    it('goes through an approval in the web app', function (): void {
        $request = inWs($this->ws, function (): string {
            $id = (string) Str::uuid7();
            DB::table('orders_change_requests')->insert(['id' => $id, 'workspace_id' => $this->ws, 'order_id' => $this->order->id, 'kind' => 'items', 'status' => 'pending', 'source' => 'customer',
                'contact_phone' => '201012345678', 'customer_text' => 'عايزة قطعة واحدة', 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });
        inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'approve-1'])->postJson("/v1/orders/{$this->order->id}/change-requests/{$request}/approve", [
            'items' => [['title' => 'فستان صيفي', 'variant' => 'M / أزرق', 'sku' => 'DRS-01-M', 'quantity' => 1, 'unit_price' => 45000]], 'notify' => false,
        ])->assertOk();

        expect($this->shop->total())->toBe(51000)->and(array_column($this->shop->lines, 'quantity'))->toBe([1]);
    });

    it('never makes the same change twice when the answer to the commit got lost', function (): void {
        $this->shop->loseAnswerOf = 'orderEditCommit';
        agreeItems([new OrderItemInput('فستان صيفي', 2, 45000, 'DRS-01-M', 'M / أزرق'), new OrderItemInput('حزام جلد', 1, 60000), new OrderItemInput('فستان صيفي', 1, 45000, 'DRS-01-L', 'L / أزرق')]);
        expect(agreedOrder()->items_synced_at)->toBeNull(); // Trik doesn't know yet

        runWriteBack('items'); // the queue's retry
        expect(array_count_values($this->shop->ops())['orderEditCommit'])->toBe(1)
            ->and(array_column($this->shop->lines, 'quantity'))->toBe([2, 1, 1])
            ->and(agreedOrder()->items_synced_at)->not->toBeNull();
        runWriteBack('items'); // and nothing is left to say
        expect(array_count_values($this->shop->ops())['orderEditBegin'])->toBe(2);
    });

    it('never overwrites an order that was changed in Shopify meanwhile, and says so', function (): void {
        $this->shop->lines['14002']['quantity'] = 2; // the seller added a belt there; the webhook is still on its way
        agreeItems([new OrderItemInput('فستان صيفي', 1, 45000, 'DRS-01-M', 'M / أزرق')]);

        expect($this->shop->ops())->toBe(['orderEditBegin'])
            ->and(array_column($this->shop->lines, 'quantity'))->toBe([2, 2])
            ->and(orderTold('store_update_failed')[0])->toMatchArray(['store' => 'shopify', 'what' => 'items', 'reason' => 'changed-in-store'])
            ->and(orderTold('store_updated'))->toBe([]);

        // its late webhook doesn't take the agreed items away; once somebody makes the two match there, Shopify is followed again
        $this->shop->updatedAt = now()->addSecond()->toIso8601String();
        shopifyHook('orders/updated', $this->shop->webhook())->assertOk();
        expect(agreedOrder()->total)->toBe(51000);
        $this->shop->lines = ['14001' => [...$this->shop->lines['14001'], 'quantity' => 1]];
        $this->shop->updatedAt = now()->addSeconds(2)->toIso8601String();
        shopifyHook('orders/updated', $this->shop->webhook())->assertOk();
        expect(agreedOrder()->items_synced_at)->not->toBeNull()->and(agreedOrder()->total)->toBe(51000);
    });

    it('never guesses a size: nothing changes in Shopify when the product is not certain', function (): void {
        // the size was typed over, the SKU is still the old one's
        agreeItems([new OrderItemInput('فستان صيفي', 2, 45000, 'DRS-01-M', 'XL / أزرق'), new OrderItemInput('حزام جلد', 1, 60000)]);
        expect($this->shop->ops())->not->toContain('orderEditCommit')->and(orderTold('store_update_failed')[0]['reason'])->toBe('product-not-found');

        // without an SKU: the product exists, that size doesn't
        agreeItems([new OrderItemInput('فستان صيفي', 2, 45000, null, 'XL / أزرق'), new OrderItemInput('حزام جلد', 1, 60000)]);
        expect($this->shop->ops())->not->toContain('orderEditCommit')->and(orderTold('store_update_failed')[1]['reason'])->toBe('product-not-found');
    });

    it('comes to the total the customer agreed to, or changes nothing', function (): void {
        // a free gift, free delivery and 50 off: what Shopify counts over it is one discount with its reason
        agreeItems([new OrderItemInput('فستان صيفي', 2, 45000, 'DRS-01-M', 'M / أزرق'), new OrderItemInput('حزام جلد', 1, 60000), new OrderItemInput('شنطة هدية', 1, 0)], 0, 5000);
        expect($this->shop->total())->toBe(145000)->and($this->shop->shipping)->toBe(0)
            ->and(collect($this->shop->calls)->firstWhere(0, 'orderEditAddCustomItem')[1])->toMatchArray(['title' => 'شنطة هدية', 'price' => ['amount' => '0.00', 'currencyCode' => 'EGP'], 'quantity' => 1])
            ->and(collect($this->shop->calls)->firstWhere(0, 'orderEditAddLineItemDiscount')[1]['discount'])->toBe(['description' => 'Agreed on WhatsApp (Trik)', 'fixedValue' => ['amount' => '50.00', 'currencyCode' => 'EGP']]);

        // a price higher than Shopify's can't be written there: the seller is told
        $commits = array_count_values($this->shop->ops())['orderEditCommit'];
        agreeItems([new OrderItemInput('فستان صيفي', 2, 50000, 'DRS-01-M', 'M / أزرق')]);
        expect(array_count_values($this->shop->ops())['orderEditCommit'])->toBe($commits)->and(orderTold('store_update_failed')[0]['reason'])->toBe('total-differs');
    });

    it('writes the second of two quick changes from what the first one left', function (): void {
        Queue::fake([SendOutgoingMessage::class, WriteBackShopifyOrder::class]);
        agreeItems([new OrderItemInput('فستان صيفي', 1, 45000, 'DRS-01-M', 'M / أزرق')]);
        // while Shopify answers the first, the customer changes their mind
        $shop = $this->shop;
        $raced = false;
        Http::swap(new Factory);
        Http::fake(function (Request $r) use ($shop, &$raced) {
            if (! $raced && str_contains((string) $r['query'], 'orderEditCommit')) {
                $raced = true;
                agreeItems([new OrderItemInput('فستان صيفي', 3, 45000, 'DRS-01-M', 'M / أزرق')]);
            }

            return $shop->answer($r);
        });
        runWriteBack('items');
        expect(agreedOrder()->items_synced_at)->toBeNull()->and(agreedOrder()->items_base['lines'][0]['quantity'])->toBe(1);
        runWriteBack('items');
        expect(array_column($shop->lines, 'quantity'))->toBe([3])->and(agreedOrder()->items_synced_at)->not->toBeNull();
    });

    it('tells the seller when Shopify needs a new approval, does not let the order be edited, or never answers', function (): void {
        inWs($this->ws, fn () => Store::query()->update(['scopes' => 'read_orders,write_orders']));
        agreeItems([new OrderItemInput('حزام جلد', 1, 60000)]);
        expect($this->shop->calls)->toBe([])->and(orderTold('store_update_failed')[0]['reason'])->toBe('missing-scope');

        inWs($this->ws, fn () => Store::query()->update(['scopes' => SHOPIFY_SCOPES_WITH_EDITS]));
        $this->shop->editable = false;
        runWriteBack('items');
        expect(orderTold('store_update_failed')[1])->toMatchArray(['reason' => 'not-editable', 'error' => 'Fulfilled orders can\'t be edited']);

        (new WriteBackShopifyOrder($this->ws, $this->order->id, 'items'))->failed(new RuntimeException('attempted too many times'));
        expect(orderTold('store_update_failed')[2]['reason'])->toBe('no-answer');
    });

    it('keeps the same goods sold twice, one of them as a gift, on their own lines', function (): void {
        $this->shop->lines['14003'] = ['title' => 'حزام جلد', 'variant' => null, 'sku' => null, 'quantity' => 1, 'price' => 0];
        $this->shop->updatedAt = now()->addSecond()->toIso8601String();
        shopifyHook('orders/updated', $this->shop->webhook())->assertOk();
        agreeItems([new OrderItemInput('فستان صيفي', 1, 45000, 'DRS-01-M', 'M / أزرق'), new OrderItemInput('حزام جلد', 1, 60000), new OrderItemInput('حزام جلد', 1, 0)]);
        expect($this->shop->ops())->toBe(['orderEditBegin', 'orderEditSetQuantity', 'orderEditCommit'])->and(array_column($this->shop->lines, 'quantity'))->toBe([1, 1, 1]);
    });

    it('says that a store no longer connected does not have the change', function (): void {
        inWs($this->ws, fn () => Store::query()->update(['status' => 'uninstalled', 'access_token' => null]));
        agreeItems([new OrderItemInput('حزام جلد', 1, 60000)]);
        expect($this->shop->calls)->toBe([])->and(orderTold('store_update_failed'))->toHaveCount(1)->and(orderTold('store_update_failed')[0]['reason'])->toBe('disconnected');
    });

    it('respects the switch, and waits its turn while another write about the order runs', function (): void {
        $lock = Cache::lock('commerce-writes:'.$this->order->id, 70);
        $lock->get();
        agreeItems([new OrderItemInput('حزام جلد', 1, 60000)]);
        expect($this->shop->calls)->toBe([]);
        $lock->release();
        inWs($this->ws, fn () => Store::query()->update(['settings' => ['write_items' => false]]));
        runWriteBack('items');
        expect($this->shop->calls)->toBe([])->and(agreedOrder()->items_synced_at)->toBeNull();
    });
});

describe('what the customer paid', function (): void {
    it('is a payment on the order on Shopify Plus: what is outstanding there is what the courier collects', function (): void {
        $this->shop->plus = true;
        onAgreedOrder(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 20000, null));

        expect($this->shop->received)->toBe(20000)->and($this->shop->tags)->toBe([])->and($this->shop->note)->toBe('اتصل قبل ما تيجي')
            ->and(orderTold('store_updated'))->toEqual([['store' => 'shopify', 'what' => ['payment']]]);
        runWriteBack('payment'); // a retry, a second worker
        expect($this->shop->received)->toBe(20000);

        // Shopify's webhook says "partially paid": the same money, taken off once
        $this->shop->updatedAt = now()->addSecond()->toIso8601String();
        shopifyHook('orders/updated', $this->shop->webhook())->assertOk();
        expect(agreedOrder()->cod_amount)->toBe(136000)->and(agreedOrder()->payment_method)->toBe('cod');
    });

    it('is never recorded twice when the answer got lost, or when the seller entered it by hand', function (): void {
        $this->shop->plus = true;
        $this->shop->loseAnswerOf = 'orderCreateManualPayment';
        onAgreedOrder(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 20000, null));
        runWriteBack('payment');
        expect($this->shop->received)->toBe(20000)->and(array_count_values($this->shop->ops())['orderCreateManualPayment'])->toBe(1);

        shopifyHook('orders/create', [...$this->shop->webhook(), 'id' => 5820117940009, 'name' => '#1099'])->assertOk();
        $this->order = inWs($this->ws, fn () => Order::query()->where('number', '#1099')->sole());
        onAgreedOrder(fn (ManageOrder $m, string $id) => $m->paidOnline($id, 1000, 0, 'link')); // Shopify already has 200 of it
        expect($this->shop->received)->toBe(21000);
    });

    it('is a note and a tag on the other plans, one line that follows the amount, the seller\'s own note kept', function (): void {
        onAgreedOrder(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 20000, null));
        expect($this->shop->received)->toBe(0)->and($this->shop->tags)->toBe(['trik-deposit-paid'])
            ->and($this->shop->note)->toBe("اتصل قبل ما تيجي\nتريك: العميل دفع مقدم 200 ج.م. المطلوب تحصيله عند الاستلام: 1,360 ج.م.")
            ->and(orderTold('store_updated'))->toEqual([['store' => 'shopify', 'what' => ['payment-note']]]);
        $sent = count($this->shop->calls);
        runWriteBack('payment');
        expect(count($this->shop->calls))->toBe($sent + 1); // looked, nothing to change

        agreeItems([new OrderItemInput('فستان صيفي', 2, 45000, 'DRS-01-M', 'M / أزرق')]); // no belt: less to collect
        expect($this->shop->note)->toBe("اتصل قبل ما تيجي\nتريك: العميل دفع مقدم 200 ج.م. المطلوب تحصيله عند الاستلام: 760 ج.م.")->and(agreedOrder()->cod_amount)->toBe(76000);
    });

    it('is a full payment on every plan, and a later webhook never asks for the money again', function (): void {
        inWs($this->ws, fn () => Store::query()->update(['settings' => ['write_payment' => false]]));
        onAgreedOrder(fn (ManageOrder $m, string $id) => $m->paidOnline($id, 156000, 0, 'link'));
        expect($this->shop->received)->toBe(0);
        // Shopify doesn't know, and says "pending" again
        $this->shop->updatedAt = now()->addSecond()->toIso8601String();
        shopifyHook('orders/updated', [...$this->shop->webhook(), 'note' => 'x', 'fulfillments' => [['tracking_company' => 'Bosta', 'tracking_number' => '1']]])->assertOk();
        expect(agreedOrder()->cod_amount)->toBe(0)->and(agreedOrder()->payment_method)->toBe('prepaid');

        inWs($this->ws, fn () => Store::query()->update(['settings' => ['write_payment' => true]]));
        runWriteBack('payment');
        expect($this->shop->received)->toBe(156000)->and(collect($this->shop->calls)->firstWhere(0, 'orderCreateManualPayment')[1])->toBe(['id' => 'gid://shopify/Order/5820117942336']);
    });

    it('keeps the discount for paying online out of what is collected, and says so where Shopify still counts it', function (): void {
        onAgreedOrder(fn (ManageOrder $m, string $id) => $m->paidOnline($id, 146000, 10000, 'link'));
        $this->shop->updatedAt = now()->addSecond()->toIso8601String();
        shopifyHook('orders/updated', $this->shop->webhook())->assertOk();
        expect(agreedOrder()->total)->toBe(146000)->and(agreedOrder()->cod_amount)->toBe(0)
            ->and($this->shop->note)->toContain('المطلوب تحصيله عند الاستلام: 0 ج.م');
    });

    it('is never a second payment beside a card the seller has yet to capture', function (): void {
        $this->shop->plus = true;
        $this->shop->financial = 'AUTHORIZED';
        shopifyHook('orders/create', [...$this->shop->webhook(), 'id' => 5820117940011, 'name' => '#1101'])->assertOk();
        $this->order = inWs($this->ws, fn () => Order::query()->where('number', '#1101')->sole());
        expect($this->order->payment_method)->toBe('prepaid');
        agreeItems([new OrderItemInput('فستان صيفي', 2, 45000, 'DRS-01-L', 'L / أزرق'), new OrderItemInput('حزام جلد', 1, 60000)]); // another size, the same total
        expect(array_column($this->shop->lines, 'variant'))->toBe([null, 'L / أزرق'])->and($this->shop->received)->toBe(0)->and($this->shop->ops())->not->toContain('orderCreateManualPayment');
    });

    it('is a payment on the items Shopify has by then, also when the money was looked at first', function (): void {
        Queue::fake([SendOutgoingMessage::class, WriteBackShopifyOrder::class]);
        agreeItems([new OrderItemInput('حزام جلد', 1, 60000)]);
        onAgreedOrder(fn (ManageOrder $m, string $id) => $m->paidOnline($id, 66000, 0, 'link'));
        runWriteBack('payment'); // a second worker was faster: Shopify still wants the old total, and takes no part of it
        expect($this->shop->received)->toBe(0)->and($this->shop->tags)->toBe(['trik-deposit-paid']);
        Cache::flush(); // the fake queue never lets go of its unique jobs
        Queue::fake([SendOutgoingMessage::class, WriteBackShopifyOrder::class]);
        runWriteBack('items');
        Queue::assertPushed(fn (WriteBackShopifyOrder $job): bool => $job->what === 'payment'); // once more, on the new total
        runWriteBack('payment');
        expect($this->shop->total())->toBe(66000)->and($this->shop->received)->toBe(66000)->and($this->shop->note)->toBe('اتصل قبل ما تيجي')->and($this->shop->tags)->toBe([]);
    });

    it('counts a deposit the store took itself', function (): void {
        $this->shop->received = 30000;
        shopifyHook('orders/create', [...$this->shop->webhook(), 'id' => 5820117940010, 'name' => '#1100'])->assertOk();
        expect(inWs($this->ws, fn () => Order::query()->where('number', '#1100')->sole())->cod_amount)->toBe(126000);
    });
});

it('writes a fixed address only over the address the order came with', function (): void {
    $address = ['firstName' => 'منى', 'address1' => 'عنوان تاني خالص', 'address2' => null, 'city' => 'المعادي', 'province' => 'Cairo', 'countryCodeV2' => 'EG'];
    $sent = [];
    Http::swap(new Factory);
    Http::fake(function (Request $r) use (&$sent, &$address) {
        if (str_contains((string) $r['query'], 'orderUpdate')) {
            $sent[] = $address = ['province' => 'Giza', 'countryCodeV2' => 'EG', ...$r['variables']['input']['shippingAddress']]; // it replaces the whole address

            return gqlResponse(['orderUpdate' => ['order' => ['id' => 'x'], 'userErrors' => []]]);
        }

        return gqlResponse(['order' => ['cancelledAt' => null, 'shippingAddress' => $address]]);
    });
    $fix = fn (string $street) => inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$this->order->id}", ['address' => ['governorate' => 'GZ', 'area' => 'الدقي', 'street' => $street]])->assertOk();

    $fix('شارع التحرير'); // the seller moved the order to another address in Shopify meanwhile
    expect($sent)->toBe([])->and(orderTold('store_update_failed')[0])->toMatchArray(['what' => 'address', 'reason' => 'changed-in-store']);

    $address = [...$address, 'address1' => '12 شارع التحرير', 'address2' => 'الدور التالت، شقة 7', 'city' => 'الدقي', 'province' => 'Giza']; // as the order came
    $fix('شارع مصدق');
    $fix('شارع النيل'); // over Trik's own
    expect(array_column($sent, 'address1'))->toBe(['شارع مصدق', 'شارع النيل']);
    runWriteBack('address');
    expect($sent)->toHaveCount(2);
});

it('says on the order when the courier was booked for another amount', function (): void {
    config(['trik.features.couriers' => 'all']);
    onAgreedOrder(fn (ManageOrder $m, string $id) => $m->depositPaid($id, 20000, null));
    onAgreedOrder(fn (ManageOrder $m, string $id) => $m->moveById($id, OrderStatus::Confirmed, null, 'agent'));
    [$shipment] = inWs($this->ws, fn () => app(Shipments::class)->book($this->order->id, null, 'fake', null));
    expect($shipment->cod_amount)->toBe(136000)->and(orderTold('courier_amount_differs'))->toBe([]);

    agreeItems([new OrderItemInput('حزام جلد', 1, 60000)]);
    expect(orderTold('courier_amount_differs'))->toEqual([['courier' => 'fake', 'booked' => 136000, 'amount' => 46000, 'currency' => 'EGP']]);
});
