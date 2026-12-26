<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StoreApi;

use DateTimeImmutable;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Commerce\Application\Catalog\CartInput;
use Modules\Commerce\Application\Catalog\CustomerInput;
use Modules\Commerce\Application\Catalog\Fields as F;
use Modules\Commerce\Application\Catalog\ProductInput;
use Modules\Commerce\Application\Shopify\MappedOrder;
use Modules\Commerce\Application\Shopify\UnmappableOrder;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;

/** The store API's JSON (validated by StoreApiController) into Trik's shapes, and orders back out (#121). */
final class StoreApiMapper
{
    /** @param array<string, mixed> $o */
    public function order(array $o, Store $store): MappedOrder
    {
        $customer = F::arr($o['customer'] ?? null);
        $phone = F::phone([$customer['phone'] ?? null]);
        if ($phone === null) {
            throw new UnmappableOrder('no-phone', 'customer.phone is not a phone number Trik can message on WhatsApp.');
        }
        $address = F::arr($o['address'] ?? null);
        $gov = F::str($address['governorate'] ?? null, 60);
        $governorate = $gov === null ? null : (Governorate::tryFrom(strtoupper($gov)) ?? Governorate::fromName($gov));
        $tracking = F::arr($o['tracking'] ?? null);
        $externalId = (string) $o['external_id'];

        return new MappedOrder(
            new OrderInput(
                source: OrderSource::Custom,
                externalId: $store->orderKey($externalId),
                number: F::str($o['number'] ?? null, 32) ?? '#'.mb_substr($externalId, 0, 30),
                customerPhone: $phone,
                customerName: F::str($customer['name'] ?? null),
                address: new Address(raw: F::str($address['line'] ?? null, 500), governorate: $governorate, area: F::str($address['area'] ?? null, 120), street: F::str($address['street'] ?? null, 200)),
                items: array_map(fn (array $i): OrderItemInput => new OrderItemInput(
                    (string) F::str($i['title'] ?? null), (int) $i['quantity'], (int) $i['unit_price'], F::str($i['sku'] ?? null, 100), F::str($i['variant'] ?? null), F::str($i['product_id'] ?? null, 64),
                ), F::list($o['items'] ?? null)),
                placedAt: F::date($o['placed_at'] ?? null) ?? new DateTimeImmutable,
                shipping: (int) ($o['shipping'] ?? 0),
                discount: (int) ($o['discount'] ?? 0),
                total: isset($o['total']) ? (int) $o['total'] : null,
                paymentMethod: ($o['payment_method'] ?? 'cod') === 'prepaid' ? 'prepaid' : 'cod',
                currency: F::str($o['currency'] ?? null, 3) ?? 'EGP',
                status: isset($o['status']) ? OrderStatus::from((string) $o['status']) : null,
                note: F::str($o['note'] ?? null, 1000),
                courier: F::str($tracking['courier'] ?? null, 60),
                trackingNumber: F::str($tracking['number'] ?? null, 100),
                trackingUrl: F::url($tracking['url'] ?? null),
            ),
            $store->orderKey($externalId),
            F::date($o['updated_at'] ?? null) ?? new DateTimeImmutable,
        );
    }

    /** @param array<string, mixed> $p */
    public function product(array $p): ProductInput
    {
        return new ProductInput(
            externalId: (string) $p['external_id'], title: (string) $p['title'], updatedAt: F::date($p['updated_at'] ?? null) ?? new DateTimeImmutable,
            status: (string) ($p['status'] ?? 'active'), sku: F::str($p['sku'] ?? null, 100), price: isset($p['price']) ? (int) $p['price'] : null,
            currency: F::str($p['currency'] ?? null, 3), stock: isset($p['stock']) ? (int) $p['stock'] : null,
            imageUrl: F::url($p['image_url'] ?? null), url: F::url($p['url'] ?? null),
            variants: array_map(fn (array $v): array => ['external_id' => (string) $v['external_id'], 'title' => (string) $v['title'], 'sku' => F::str($v['sku'] ?? null, 100), 'price' => isset($v['price']) ? (int) $v['price'] : null, 'stock' => isset($v['stock']) ? (int) $v['stock'] : null], F::list($p['variants'] ?? null)),
        );
    }

    /** @param array<string, mixed> $c */
    public function customer(array $c): CustomerInput
    {
        return new CustomerInput(
            externalId: (string) $c['external_id'], updatedAt: F::date($c['updated_at'] ?? null) ?? new DateTimeImmutable,
            phone: F::phone([$c['phone'] ?? null]), name: F::str($c['name'] ?? null), email: F::str($c['email'] ?? null),
            ordersCount: isset($c['orders_count']) ? (int) $c['orders_count'] : null, totalSpent: isset($c['total_spent']) ? (int) $c['total_spent'] : null,
            acceptsMarketing: isset($c['accepts_marketing']) ? (bool) $c['accepts_marketing'] : null,
        );
    }

    /** @param array<string, mixed> $c */
    public function cart(array $c): CartInput
    {
        return new CartInput(
            externalId: (string) $c['external_id'], updatedAt: F::date($c['updated_at'] ?? null) ?? new DateTimeImmutable,
            phone: F::phone([$c['phone'] ?? null]), name: F::str($c['name'] ?? null), email: F::str($c['email'] ?? null),
            currency: F::str($c['currency'] ?? null, 3), total: isset($c['total']) ? (int) $c['total'] : null,
            items: array_map(fn (array $i): array => ['title' => (string) $i['title'], 'quantity' => (int) $i['quantity'], 'unit_price' => isset($i['unit_price']) ? (int) $i['unit_price'] : null, 'sku' => F::str($i['sku'] ?? null, 100), 'product_id' => F::str($i['product_id'] ?? null, 64)], F::list($c['items'] ?? null)),
            recoveryUrl: F::url($c['recovery_url'] ?? null), completed: (bool) ($c['completed'] ?? false),
        );
    }

    /**
     * @param  list<array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}>  $lines  OrderReader::lines()
     * @return array<string, mixed> StoreApiOrder
     */
    public static function present(OrderSnapshot $o, array $lines): array
    {
        return [
            'id' => $o->id, 'number' => $o->number, 'external_id' => Store::storeOrderId((string) $o->externalId), 'status' => $o->status->value,
            'delivery_status' => $o->deliveryStatus?->value, 'courier' => $o->courier, 'tracking_number' => $o->trackingNumber, 'tracking_url' => $o->trackingUrl,
            'address' => (object) array_filter($o->address, fn (?string $v): bool => $v !== null), 'total' => $o->total, 'currency' => $o->currency,
            // what the customer agreed to: the items as they are now, what they paid, and what the courier still collects
            'payment_method' => $o->paymentMethod, 'amount_paid' => $o->amountPaid, 'amount_to_collect' => $o->isCod() ? $o->codAmount : 0,
            'items' => array_map(fn (array $l): array => ['title' => $l['title'], 'variant' => $l['variant'], 'sku' => $l['sku'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'product_id' => $l['external_id']], $lines),
        ];
    }
}
