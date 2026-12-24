<?php

declare(strict_types=1);

use Modules\Commerce\Application\Sheets\A1;
use Modules\Commerce\Application\Sheets\SheetColumns;
use Modules\Commerce\Application\Sheets\SheetSetup;
use Modules\Commerce\Application\Sheets\SheetStatus;
use Modules\Commerce\Application\Shopify\UnmappableOrder;
use Modules\Commerce\Application\WooCommerce\WooCommerceMapper;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Domain\OrderStatus;

function wooStore(): Store
{
    $store = new Store;
    $store->forceFill(['id' => '0193c5a2-7c1e-7d3a-9b1f-2a3b4c5d6e7f', 'platform' => Platform::WooCommerce]);

    return $store;
}

function wooFixture(array $overrides = []): array
{
    return array_replace(json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/woocommerce_order.json'), true), $overrides);
}

it('maps a WooCommerce order: money in piastres, the shipping address, the store-prefixed id', function (): void {
    $m = (new WooCommerceMapper)->order(wooFixture(), wooStore());
    $o = $m->input;

    expect($m->externalId)->toBe('2a3b4c5d6e7f:727')
        ->and(Store::storeOrderId($m->externalId))->toBe('727')
        ->and($o->number)->toBe('#727')
        ->and($o->customerName)->toBe('Mona Adel')
        ->and($o->customerPhone)->toBe('201012345678') // from billing: the shipping phone is empty
        ->and([$o->subtotal(), $o->shipping, $o->grandTotal()])->toBe([95000, 6000, 101000])
        ->and($o->address->toArray())->toMatchArray(['governorate' => 'GZ'])
        ->and($o->items[0]->variant)->toBe('Size: M')
        ->and($o->note)->toBe('اتصل قبل ما تيجي')
        ->and($o->status)->toBeNull()
        ->and($m->updatedAt->format('c'))->toBe('2026-12-15T10:00:00+00:00');
});

it('reads a Kuwaiti WooCommerce order in fils, not a tenth of them', function (): void {
    $line = wooFixture()['line_items'][0];
    $order = fn (array $over): array => wooFixture(['currency' => 'KWD', 'shipping_total' => '1.250', 'total' => '25.440', ...$over]);
    $o = (new WooCommerceMapper)->order($order(['line_items' => [[...$line, 'quantity' => 2, 'price' => 12.345, 'subtotal' => '24.690']]]), wooStore())->input;
    expect([$o->currency, $o->items[0]->unitPrice, $o->shipping, $o->discount, $o->grandTotal()])->toBe(['KWD', 12345, 1250, 500, 25440]);

    unset($line['price']); // an old plugin's line: the unit is worked out from its subtotal
    $o = (new WooCommerceMapper)->order($order(['line_items' => [[...$line, 'quantity' => 2, 'subtotal' => '24.690']]]), wooStore())->input;
    expect($o->items[0]->unitPrice)->toBe(12345);

    expect((new WooCommerceMapper)->product(['id' => 9, 'name' => 'Dates box', 'price' => '12.345'], 'KWD'))->price->toBe(12345)->currency->toBe('KWD');
});

it('has the WooCommerce plugin send a cart in the currency\'s own minor units', function (): void {
    defined('ABSPATH') || define('ABSPATH', '/');
    require_once dirname(__DIR__, 6).'/integrations/woocommerce/trik-woocommerce/includes/money.php';

    expect([trik_wc_minor(12.345, 'KWD'), trik_wc_minor(950.5, 'EGP'), trik_wc_minor(49.5, 'SAR'), trik_wc_minor(3.0, 'OMR')])->toBe([12345, 95050, 4950, 3000]);
});

it('reads WooCommerce statuses and skips what is not an order yet', function (string $status, ?OrderStatus $expected): void {
    expect((new WooCommerceMapper)->order(wooFixture(['status' => $status]), wooStore())->input->status)->toBe($expected);
})->with([['pending', null], ['processing', null], ['on-hold', null], ['completed', OrderStatus::Shipped], ['cancelled', OrderStatus::Cancelled], ['refunded', OrderStatus::Returned]]);

it('skips drafts, failed payments and orders without a phone', function (array $overrides, string $reason): void {
    expect(fn () => (new WooCommerceMapper)->order(wooFixture($overrides), wooStore()))
        ->toThrow(fn (UnmappableOrder $e) => expect($e->reason)->toBe($reason));
})->with([
    [['status' => 'checkout-draft'], 'not-an-order'],
    [['status' => 'failed'], 'not-an-order'],
    [['status' => 'pending', 'payment_method' => 'paymob'], 'not-an-order'],
    [['billing' => ['phone' => '']], 'no-phone'],
    [['line_items' => []], 'no-items'],
]);

it('parses A1 references, spreadsheet links and the statuses people type', function (): void {
    expect(A1::index('A'))->toBe(0)->and(A1::index('Z'))->toBe(25)->and(A1::index('AA'))->toBe(26)
        ->and(A1::cell("Bob's orders", 'C', 4))->toBe("'Bob''s orders'!C4")
        ->and(A1::parseCell("'Bob''s orders'!C4"))->toBe(["Bob's orders", 'C', 4])
        ->and(SheetSetup::spreadsheetId('https://docs.google.com/spreadsheets/d/1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcdEFG/edit#gid=0'))->toBe('1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789abcdEFG')
        ->and(SheetSetup::spreadsheetId('not a link'))->toBeNull();

    foreach (['مؤكد' => OrderStatus::Confirmed, ' Confirmed ' => OrderStatus::Confirmed, 'CANCELED' => OrderStatus::Cancelled, 'ملغى' => OrderStatus::Cancelled,
        'تم الشحن' => OrderStatus::Shipped, 'ready-to-ship' => OrderStatus::ReadyToShip] as $cell => $status) {
        expect(SheetStatus::parse($cell))->toBe($status);
    }
    expect(SheetStatus::parse('maybe'))->toBeNull()->and(SheetStatus::parse(''))->toBeNull()
        ->and(SheetStatus::label(OrderStatus::Delivered, 'en'))->toBe('Delivered');

    expect(SheetColumns::problem(['order_number' => 'A']))->not->toBeNull()
        ->and(SheetColumns::problem(['order_number' => 'A', 'status' => 'A']))->not->toBeNull()
        ->and(SheetColumns::problem(['order_number' => 'A', 'status' => 'C']))->toBeNull()
        ->and(SheetColumns::row(['order_number' => 'A', 'status' => 'C'], ['order_number' => '#1', 'status' => 'جديد']))->toBe(['#1', '', 'جديد']);
});
