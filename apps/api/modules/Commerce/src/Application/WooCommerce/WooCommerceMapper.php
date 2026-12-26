<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WooCommerce;

use DateTimeImmutable;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Commerce\Application\Catalog\CustomerInput;
use Modules\Commerce\Application\Catalog\Fields as F;
use Modules\Commerce\Application\Catalog\ProductInput;
use Modules\Commerce\Application\Shopify\MappedOrder;
use Modules\Commerce\Application\Shopify\UnmappableOrder;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;

/**
 * WooCommerce REST v3 objects (the same JSON in webhooks and in GET /orders, /products, /customers) into Trik's shapes.
 *
 * Orders: phone from shipping, then billing; `cod` is cash on delivery, any other method with `date_paid` is prepaid;
 * statuses: cancelled → cancelled, refunded → returned, completed → shipped (it may also mean delivered: Trik never
 * claims a delivery the courier didn't report); pending / processing / on-hold are left to Trik. Drafts, trashed and
 * failed-payment orders, and unpaid pending ones of online methods, are not orders yet (skipped). The state is the
 * governorate (WooCommerce's Egyptian codes are "EG" + the ISO 3166-2:EG suffix Trik uses; else by name).
 * Dates are read from the *_gmt fields.
 */
final class WooCommerceMapper
{
    private const STATUS = [
        'cancelled' => OrderStatus::Cancelled,
        'refunded' => OrderStatus::Returned,
        'completed' => OrderStatus::Shipped,
    ];

    /** @param array<string, mixed> $o */
    public function order(array $o, Store $store): MappedOrder
    {
        $id = F::str($o['id'] ?? null, 32);
        if ($id === null) {
            throw new UnmappableOrder('no-id', 'The order has no id.');
        }
        $status = strtolower((string) F::str($o['status'] ?? null));
        $method = strtolower((string) (F::str($o['payment_method'] ?? null) ?? 'cod'));
        $paid = F::str($o['date_paid_gmt'] ?? $o['date_paid'] ?? null) !== null;
        if (in_array($status, ['checkout-draft', 'trash', 'failed', 'auto-draft'], true) || ($status === 'pending' && $method !== 'cod' && ! $paid)) {
            throw new UnmappableOrder('not-an-order', 'Not an order yet (draft, trashed, or awaiting an online payment).');
        }

        $currency = F::str($o['currency'] ?? null, 3) ?? 'EGP';
        $items = [];
        foreach (F::list($o['line_items'] ?? null) as $line) {
            $quantity = (int) ($line['quantity'] ?? 0);
            if ($quantity < 1) {
                continue;
            }
            $unit = F::money($line['price'] ?? null, $currency) ?? (int) round((F::money($line['subtotal'] ?? null, $currency) ?? 0) / $quantity);
            $variant = [];
            foreach (F::list($line['meta_data'] ?? null) as $meta) {
                $key = F::str($meta['display_key'] ?? $meta['key'] ?? null, 60);
                $value = F::str($meta['display_value'] ?? $meta['value'] ?? null, 100);
                if ($key !== null && $value !== null && ! str_starts_with($key, '_')) {
                    $variant[] = "{$key}: {$value}";
                }
            }
            $items[] = new OrderItemInput(
                F::str($line['name'] ?? null) ?? 'Item',
                $quantity,
                max(0, $unit),
                F::str($line['sku'] ?? null, 100),
                $variant === [] ? null : mb_substr(implode(' · ', $variant), 0, 255),
                F::str($line['id'] ?? null, 64),
            );
        }
        if ($items === []) {
            throw new UnmappableOrder('no-items', 'The order has no items.');
        }

        $shipping = F::arr($o['shipping'] ?? null);
        $billing = F::arr($o['billing'] ?? null);
        $phone = F::phone([$shipping['phone'] ?? null, $billing['phone'] ?? null]);
        if ($phone === null) {
            throw new UnmappableOrder('no-phone', 'The order has no usable phone number, so it cannot be confirmed on WhatsApp.');
        }
        $to = ($shipping['address_1'] ?? '') !== '' ? $shipping : $billing;
        $name = trim(((string) F::str($to['first_name'] ?? null)).' '.((string) F::str($to['last_name'] ?? null)));

        $subtotal = array_sum(array_map(fn (OrderItemInput $i): int => $i->total(), $items));
        $shippingCost = F::money($o['shipping_total'] ?? null, $currency) ?? 0;
        $total = F::money($o['total'] ?? null, $currency);
        $discount = $total === null ? (F::money($o['discount_total'] ?? null, $currency) ?? 0) : min(max(0, $subtotal + $shippingCost - $total), $subtotal + $shippingCost);

        return new MappedOrder(
            new OrderInput(
                source: OrderSource::WooCommerce,
                externalId: $store->orderKey($id),
                number: '#'.(F::str($o['number'] ?? null, 30) ?? $id),
                customerPhone: $phone,
                customerName: $name === '' ? null : mb_substr($name, 0, 255),
                address: $this->address($to),
                items: $items,
                placedAt: self::gmt($o, 'date_created') ?? new DateTimeImmutable,
                shipping: $shippingCost,
                discount: $discount,
                total: $total,
                paymentMethod: $method !== 'cod' && $paid ? 'prepaid' : 'cod',
                currency: $currency,
                status: self::STATUS[$status] ?? null,
                note: F::str($o['customer_note'] ?? null, 1000),
            ),
            $store->orderKey($id),
            self::gmt($o, 'date_modified') ?? self::gmt($o, 'date_created') ?? new DateTimeImmutable,
        );
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  string  $currency  the workspace's: WooCommerce's product carries a price without its currency
     */
    public function product(array $p, string $currency, bool $deleted = false): ?ProductInput
    {
        $id = F::str($p['id'] ?? null, 64);
        if ($id === null) {
            return null;
        }
        $status = match ($p['status'] ?? 'publish') {
            'publish' => 'active',
            'trash' => 'deleted',
            'draft', 'pending', 'private' => 'draft',
            default => 'active',
        };

        return new ProductInput(
            externalId: $id,
            title: F::str($p['name'] ?? null, 500) ?? 'Product '.$id,
            updatedAt: self::gmt($p, 'date_modified') ?? new DateTimeImmutable,
            status: $deleted ? 'deleted' : $status,
            sku: F::str($p['sku'] ?? null, 100),
            price: F::money($p['price'] ?? null, $currency),
            currency: $currency,
            stock: self::stock($p),
            imageUrl: F::url(F::list($p['images'] ?? null)[0]['src'] ?? null),
            url: F::url($p['permalink'] ?? null),
        );
    }

    /**
     * Null: not tracked, or sold without stock on purpose (backorders), so never out of stock.
     *
     * @param  array<string, mixed>  $p
     */
    private static function stock(array $p): ?int
    {
        $stock = ($p['manage_stock'] ?? false) === true ? F::int($p['stock_quantity'] ?? null) : null;

        return $stock !== null && $stock <= 0 && ($p['backorders_allowed'] ?? false) === true ? null : $stock;
    }

    /** @param array<string, mixed> $c */
    public function customer(array $c): ?CustomerInput
    {
        $id = F::str($c['id'] ?? null, 64);
        if ($id === null || $id === '0') {
            return null;
        }
        $billing = F::arr($c['billing'] ?? null);
        $shipping = F::arr($c['shipping'] ?? null);
        $name = trim(((string) F::str($c['first_name'] ?? null)).' '.((string) F::str($c['last_name'] ?? null)));

        return new CustomerInput(
            externalId: $id,
            updatedAt: self::gmt($c, 'date_modified') ?? new DateTimeImmutable,
            phone: F::phone([$shipping['phone'] ?? null, $billing['phone'] ?? null]),
            name: $name === '' ? null : $name,
            email: F::str($c['email'] ?? null),
        );
    }

    /** @param array<string, mixed> $a */
    private function address(array $a): Address
    {
        $s = fn (string $k): ?string => F::str($a[$k] ?? null, 200);
        $raw = implode('، ', array_values(array_filter([$s('address_1'), $s('address_2'), $s('city'), $s('state')], fn (?string $v): bool => $v !== null)));
        $state = $s('state');
        $governorate = null;
        if ($state !== null && in_array($s('country'), ['EG', null], true)) {
            $governorate = preg_match('/^EG([A-Z]{1,4})$/', strtoupper($state), $m) === 1 ? Governorate::tryFrom($m[1]) : Governorate::fromName($state);
        }

        return new Address(
            raw: $raw === '' ? null : mb_substr($raw, 0, 500),
            governorate: $governorate,
            area: $s('city') === null ? null : mb_substr((string) $s('city'), 0, 120),
            street: $s('address_1'),
        );
    }

    /**
     * WooCommerce's GMT fields have no offset ("2026-12-15T10:00:00").
     *
     * @param  array<string, mixed>  $o
     */
    private static function gmt(array $o, string $field): ?DateTimeImmutable
    {
        $gmt = F::str($o[$field.'_gmt'] ?? null, 40);
        if ($gmt !== null) {
            return F::date(preg_match('/(Z|[+-]\d\d:?\d\d)$/', $gmt) === 1 ? $gmt : $gmt.'Z');
        }

        return F::date($o[$field] ?? null);
    }
}
