<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use Closure;
use Modules\Addresses\Domain\Currency;
use Modules\Commerce\Application\Shopify\ShopifyOrderEdits;
use Modules\Commerce\Domain\Money;
use Modules\Orders\Application\ItemsEdit;
use Modules\Orders\Domain\OrderLines;

/**
 * Puts the items agreed in Trik on the Shopify order (#111, #116) with one order edit: quantities (what comes off goes back
 * to stock), other variants, new items and the delivery fee, without emailing the customer.
 *
 * Nothing is committed unless the order in Shopify is still the one the change was agreed on, every product is certainly
 * the right one, and the order comes to the agreed total. A change already there (a retry after an answer that got lost, or
 * somebody made it by hand) is not made again.
 *
 * @phpstan-import-type AgreedLine from LinePlan
 */
final class ShopifyItems
{
    private string $edit = '';

    /** @var array<string, mixed> the calculated order after the last step */
    private array $calculated = [];

    /** @param Closure(string, array<string, mixed>, string): array<string, mixed> $call runs a document and returns the named field, its user errors refused */
    public function __construct(private readonly Closure $call) {}

    /** @return array{changed: bool, updated_at: string|null} */
    public function write(string $gid, ItemsEdit $edit): array
    {
        $order = (array) data_get($this->step(ShopifyOrderEdits::BEGIN, ['id' => $gid], 'orderEditBegin'), 'calculatedOrder');
        $original = (array) ($order['originalOrder'] ?? []);
        $this->edit = (string) ($order['id'] ?? '');
        if (($original['cancelledAt'] ?? null) !== null || ($original['merchantEditable'] ?? true) !== true || data_get($order, 'lineItems.pageInfo.hasNextPage') === true) {
            throw new WriteRefused(WriteRefused::NOT_EDITABLE, implode('; ', array_map(strval(...), array_filter((array) ($original['merchantEditableErrors'] ?? []), is_scalar(...)))) ?: 'Shopify does not let this order be edited.');
        }

        $store = [];
        $worth = []; // line id => its quantity and the price of a piece: where a discount fits
        foreach ((array) data_get($order, 'lineItems.nodes', []) as $l) {
            $quantity = (int) data_get($l, 'quantity');
            if ($quantity > 0) {
                $store[] = ['id' => (string) data_get($l, 'id'), 'title' => (string) data_get($l, 'title'), 'variant' => self::str(data_get($l, 'variantTitle')),
                    'sku' => self::str(data_get($l, 'sku')), 'quantity' => $quantity];
                $worth[(string) data_get($l, 'id')] = ['quantity' => $quantity, 'price' => $this->minor(data_get($l, 'discountedUnitPriceSet.shopMoney.amount'), $edit->currency)];
            }
        }
        $updatedAt = self::str($original['updatedAt'] ?? null);
        if (OrderLines::same($edit->lines, $store) && $this->total($edit->currency) === $edit->storeTotal) {
            return ['changed' => false, 'updated_at' => $updatedAt];
        }
        if ($edit->baseLines === null || ! OrderLines::same($edit->baseLines, $store)) {
            throw new WriteRefused(WriteRefused::CHANGED, 'The items were changed in Shopify too.');
        }
        if (($original['currencyCode'] ?? $edit->currency) !== $edit->currency || ($original['presentmentCurrencyCode'] ?? $edit->currency) !== $edit->currency) {
            throw new WriteRefused(WriteRefused::NOT_EDITABLE, 'The customer paid in another currency than the store\'s.');
        }

        $plan = LinePlan::of($store, $edit->lines);
        foreach ($plan->quantities as $id => $quantity) {
            if ($quantity !== $worth[$id]['quantity']) {
                $this->step(ShopifyOrderEdits::SET_QUANTITY, ['id' => $this->edit, 'line' => $id, 'quantity' => $quantity], 'orderEditSetQuantity');
                $worth[$id] = ['quantity' => $quantity, 'price' => $worth[$id]['price']];
            }
        }
        foreach ($plan->add as $line) {
            $variant = $this->variant($line);
            $added = $variant === null
                ? $this->step(ShopifyOrderEdits::ADD_CUSTOM, ['id' => $this->edit, 'title' => $line['title'].($line['variant'] === null ? '' : ' ('.$line['variant'].')'),
                    'price' => $this->money($line['unit_price'], $edit->currency), 'quantity' => $line['quantity']], 'orderEditAddCustomItem')
                : $this->step(ShopifyOrderEdits::ADD_VARIANT, ['id' => $this->edit, 'variant' => $variant, 'quantity' => $line['quantity']], 'orderEditAddVariant');
            $id = self::str(data_get($added, 'calculatedLineItem.id'));
            if ($id !== null) {
                $worth[$id] = ['quantity' => $line['quantity'], 'price' => $this->minor(data_get($added, 'calculatedLineItem.discountedUnitPriceSet.shopMoney.amount'), $edit->currency)];
            }
        }
        if ($edit->baseShipping !== null && $edit->baseShipping !== $edit->shipping) {
            $this->shipping((array) ($order['shippingLines'] ?? []), $edit);
        }
        $this->agree($edit, $worth, ($original['taxesIncluded'] ?? true) === true);

        $done = $this->step(ShopifyOrderEdits::COMMIT, ['id' => $this->edit, 'note' => 'Changed with the customer in Trik'], 'orderEditCommit');

        return ['changed' => true, 'updated_at' => self::str(data_get($done, 'order.updatedAt'))];
    }

    /**
     * Shopify must ask for the agreed total. What it counts over it (its price is higher, an order discount got smaller) is
     * taken off one line, with its reason; under it, or because of taxes on top, a person settles it in Shopify.
     *
     * @param  array<string, array{quantity: int, price: int}>  $worth
     */
    private function agree(ItemsEdit $edit, array $worth, bool $taxesIncluded): void
    {
        $over = $this->total($edit->currency) - $edit->storeTotal;
        $taxes = array_sum(array_map(fn (mixed $t): int => $this->minor(data_get($t, 'priceSet.shopMoney.amount'), $edit->currency), (array) ($this->calculated['taxLines'] ?? [])));
        if ($over > 0 && ($taxesIncluded || $taxes === 0)) {
            // a line of one piece first: a fixed discount means the same whether Shopify counts it per piece or per line
            $fits = array_filter($worth, fn (array $w): bool => $w['quantity'] > 0 && $over <= $w['quantity'] * $w['price']);
            uasort($fits, fn (array $a, array $b): int => $a['quantity'] <=> $b['quantity']);
            $line = array_key_first($fits);
            if ($line !== null) {
                $this->step(ShopifyOrderEdits::ADD_DISCOUNT, ['id' => $this->edit, 'line' => (string) $line,
                    'discount' => ['description' => 'Agreed on WhatsApp (Trik)', 'fixedValue' => $this->money($over, $edit->currency)]], 'orderEditAddLineItemDiscount');
            }
        }
        $total = $this->total($edit->currency);
        if ($total !== $edit->storeTotal) {
            throw new WriteRefused(WriteRefused::TOTAL, 'Shopify would come to '.Currency::plain($total, $edit->currency).', the customer agreed to '.Currency::plain($edit->storeTotal, $edit->currency).'.');
        }
    }

    /** @param array<mixed> $lines */
    private function shipping(array $lines, ItemsEdit $edit): void
    {
        $title = null;
        foreach ($lines as $l) {
            $title ??= self::str(data_get($l, 'title'));
            $this->step(ShopifyOrderEdits::REMOVE_SHIPPING, ['id' => $this->edit, 'line' => (string) data_get($l, 'id')], 'orderEditRemoveShippingLine');
        }
        if ($edit->shipping > 0) {
            $this->step(ShopifyOrderEdits::ADD_SHIPPING, ['id' => $this->edit, 'shipping' => ['title' => $title ?? 'Shipping', 'price' => $this->money($edit->shipping, $edit->currency)]], 'orderEditAddShippingLine');
        }
    }

    /**
     * The one variant of the shop that is this line, or null for something the shop doesn't sell (added as a custom item,
     * with the customer's words). Two that could be it, or a size the product doesn't have, are never guessed.
     *
     * @param  AgreedLine  $line
     */
    private function variant(array $line): ?string
    {
        $quote = fn (string $s): string => '"'.addcslashes($s, '"\\').'"';
        $found = [];
        if (self::str($line['sku']) !== null) {
            $nodes = (array) data_get($this->read(ShopifyOrderEdits::VARIANTS_BY_SKU, ['query' => 'sku:'.$quote((string) $line['sku'])]), 'productVariants.nodes', []);
            $candidates = array_map(fn (mixed $v): array => ['id' => (string) data_get($v, 'id'), 'title' => (string) data_get($v, 'product.title'), 'variant' => self::str(data_get($v, 'title')), 'sku' => self::str(data_get($v, 'sku')), 'quantity' => 1], $nodes);
        } else {
            $candidates = [];
            foreach ((array) data_get($this->read(ShopifyOrderEdits::PRODUCTS_BY_TITLE, ['query' => 'title:'.$quote($line['title'])]), 'products.nodes', []) as $p) {
                foreach ((array) data_get($p, 'variants.nodes', []) as $v) {
                    $candidates[] = ['id' => (string) data_get($v, 'id'), 'title' => (string) data_get($p, 'title'), 'variant' => self::str(data_get($v, 'title')), 'sku' => null, 'quantity' => 1];
                }
            }
        }
        foreach ($candidates as $c) {
            if (OrderLines::match($line, $c)) {
                $found[] = $c['id'];
            }
        }
        if (count($found) === 1) {
            return $found[0];
        }
        $sold = $line['sku'] !== null || $found !== [] || array_filter($candidates, fn (array $c): bool => OrderLines::match([...$line, 'variant' => null], [...$c, 'variant' => null])) !== [];
        if ($sold) {
            throw new WriteRefused(WriteRefused::PRODUCT, 'No single variant in Shopify is certainly "'.$line['title'].($line['variant'] === null ? '' : ' / '.$line['variant']).'".');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function step(string $document, array $variables, string $field): array
    {
        $answer = (array) (($this->call)($document, $variables, $field)[$field] ?? []);
        if (is_array($answer['calculatedOrder'] ?? null)) {
            $this->calculated = $answer['calculatedOrder'];
        }

        return $answer;
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function read(string $document, array $variables): array
    {
        return ($this->call)($document, $variables, '');
    }

    private function total(string $currency): int
    {
        return $this->minor(data_get($this->calculated, 'totalPriceSet.shopMoney.amount'), $currency);
    }

    private function minor(mixed $amount, string $currency): int
    {
        return is_string($amount) || is_int($amount) || is_float($amount) ? Money::minor($amount, $currency) : 0;
    }

    /** @return array{amount: string, currencyCode: string} */
    private function money(int $minor, string $currency): array
    {
        return ['amount' => Currency::plain($minor, $currency), 'currencyCode' => $currency];
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
