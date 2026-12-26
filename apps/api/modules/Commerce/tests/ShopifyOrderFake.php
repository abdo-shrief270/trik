<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;

/**
 * One order in a Shopify that keeps what it is told: order editing (staged until the commit) and manual payments, with the
 * shapes of Shopify's public docs (Admin API 2026-10). Not a real shop: what Shopify itself would say is as documented.
 */
final class ShopifyOrderFake
{
    /** @var array<string, array{title: string, variant: string|null, sku: string|null, quantity: int, price: int}> line id => line, money in minor units */
    public array $lines = [];

    /** @var array<string, array{product: string, title: string, sku: string|null, price: int}> variant id => variant */
    public array $variants = [];

    public int $shipping = 6000;

    public int $discount = 0;

    public int $received = 0;

    public bool $plus = false;

    /** What displayFinancialStatus says instead of what was received (AUTHORIZED: a card the seller has yet to capture). */
    public ?string $financial = null;

    public bool $editable = true;

    public string $note = 'اتصل قبل ما تيجي';

    /** @var list<string> */
    public array $tags = [];

    public string $updatedAt;

    /** @var list<array{0: string, 1: array<string, mixed>}> every document sent, in order */
    public array $calls = [];

    /** The named mutation is done, but its answer never comes (once). */
    public ?string $loseAnswerOf = null;

    /** @var array{lines: array<string, mixed>, shipping: int, discount: int}|null the open edit */
    private ?array $staged = null;

    private int $next = 900;

    public function __construct()
    {
        $this->updatedAt = now()->subMinutes(5)->toIso8601String();
    }

    /** @return list<string> the mutations and queries, by name */
    public function ops(): array
    {
        return array_column($this->calls, 0);
    }

    public function total(): int
    {
        return self::sum($this->lines) + $this->shipping - $this->discount;
    }

    /** The order as its webhook tells it. */
    public function webhook(): array
    {
        $lines = [];
        foreach ($this->lines as $id => $l) {
            $lines[] = ['id' => (int) $id, 'title' => $l['title'], 'variant_title' => $l['variant'], 'sku' => $l['sku'] ?? '', 'quantity' => $l['quantity'], 'current_quantity' => $l['quantity'], 'price' => self::amount($l['price'])];
        }

        return webhookOrder([
            'updated_at' => $this->updatedAt, 'line_items' => $lines, 'note' => $this->note,
            'financial_status' => $this->financial !== null ? strtolower($this->financial) : ($this->received === 0 ? 'pending' : ($this->received >= $this->total() ? 'paid' : 'partially_paid')),
            'current_total_price' => self::amount($this->total()), 'total_price' => self::amount($this->total()),
            'total_outstanding' => self::amount($this->total() - $this->received), 'current_total_discounts' => self::amount($this->discount), 'total_discounts' => self::amount($this->discount),
            'total_shipping_price_set' => ['shop_money' => ['amount' => self::amount($this->shipping), 'currency_code' => 'EGP']],
        ]);
    }

    public function answer(Request $r): PromiseInterface
    {
        $q = (string) $r['query'];
        $v = (array) ($r['variables'] ?? []);
        $ops = ['orderEditBegin', 'orderEditSetQuantity', 'orderEditAddVariant', 'orderEditAddCustomItem', 'orderEditAddLineItemDiscount', 'orderEditRemoveShippingLine', 'orderEditAddShippingLine',
            'orderEditCommit', 'orderCreateManualPayment', 'orderUpdate', 'tagsAdd', 'tagsRemove', 'orderCancel', 'productVariants', 'products', 'shopifyPlus'];
        $op = array_values(array_filter($ops, fn (string $o): bool => str_contains($q, $o)))[0] ?? 'other';
        $this->calls[] = [$op, $v];
        $data = $this->run($op, $v);
        if ($this->loseAnswerOf === $op) {
            $this->loseAnswerOf = null;
            throw new ConnectionException('Operation timed out');
        }

        return gqlResponse($data);
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array<string, mixed>
     */
    private function run(string $op, array $v): array
    {
        $calculated = fn (array $more = []): array => [$op => [...$more, 'calculatedOrder' => $this->calculated(), 'userErrors' => []]];
        switch ($op) {
            case 'orderEditBegin':
                $this->staged = ['lines' => $this->lines, 'shipping' => $this->shipping, 'discount' => $this->discount];

                return [$op => ['calculatedOrder' => [...$this->calculated(),
                    'shippingLines' => $this->shipping === 0 ? [] : [['id' => 'gid://shopify/CalculatedShippingLine/1', 'title' => 'Standard', 'price' => self::money($this->shipping)]],
                    'lineItems' => ['pageInfo' => ['hasNextPage' => false], 'nodes' => array_map(fn (string $id): array => [
                        'id' => 'gid://shopify/CalculatedLineItem/'.$id, 'title' => $this->lines[$id]['title'], 'variantTitle' => $this->lines[$id]['variant'], 'sku' => $this->lines[$id]['sku'],
                        'quantity' => $this->lines[$id]['quantity'], 'discountedUnitPriceSet' => self::money($this->lines[$id]['price']),
                    ], array_map(strval(...), array_keys($this->lines)))],
                    'originalOrder' => ['cancelledAt' => null, 'merchantEditable' => $this->editable, 'merchantEditableErrors' => $this->editable ? [] : ['Fulfilled orders can\'t be edited'],
                        'taxesIncluded' => true, 'currencyCode' => 'EGP', 'presentmentCurrencyCode' => 'EGP', 'updatedAt' => $this->updatedAt],
                ], 'userErrors' => []]];
            case 'orderEditSetQuantity':
                $this->staged['lines'][self::id($v['line'])]['quantity'] = $v['quantity'];

                return $calculated();
            case 'orderEditAddVariant':
                $variant = $this->variants[self::id($v['variant'])];
                $id = (string) $this->next++;
                $this->staged['lines'][$id] = ['title' => $variant['product'], 'variant' => $variant['title'], 'sku' => $variant['sku'], 'quantity' => $v['quantity'], 'price' => $variant['price']];

                return $calculated(['calculatedLineItem' => ['id' => 'gid://shopify/CalculatedLineItem/'.$id, 'discountedUnitPriceSet' => self::money($variant['price'])]]);
            case 'orderEditAddCustomItem':
                $id = (string) $this->next++;
                $price = (int) round((float) $v['price']['amount'] * 100);
                $this->staged['lines'][$id] = ['title' => $v['title'], 'variant' => null, 'sku' => null, 'quantity' => $v['quantity'], 'price' => $price];

                return $calculated(['calculatedLineItem' => ['id' => 'gid://shopify/CalculatedLineItem/'.$id, 'discountedUnitPriceSet' => self::money($price)]]);
            case 'orderEditAddLineItemDiscount':
                $this->staged['discount'] += (int) round((float) $v['discount']['fixedValue']['amount'] * 100);

                return $calculated();
            case 'orderEditRemoveShippingLine':
                $this->staged['shipping'] = 0;

                return $calculated();
            case 'orderEditAddShippingLine':
                $this->staged['shipping'] = (int) round((float) $v['shipping']['price']['amount'] * 100);

                return $calculated();
            case 'orderEditCommit':
                $this->lines = array_filter($this->staged['lines'], fn (array $l): bool => $l['quantity'] > 0);
                [$this->shipping, $this->discount] = [$this->staged['shipping'], $this->staged['discount']];
                $this->touch();

                return [$op => ['order' => ['id' => $v['id'], 'updatedAt' => $this->updatedAt], 'userErrors' => []]];
            case 'orderCreateManualPayment':
                if (isset($v['amount']) && ! $this->plus) {
                    return [$op => ['order' => null, 'userErrors' => [['field' => ['amount'], 'message' => 'Amount requires Shopify Plus']]]];
                }
                $this->received += isset($v['amount']) ? (int) round((float) $v['amount']['amount'] * 100) : $this->total() - $this->received;
                $this->touch();

                return [$op => ['order' => $this->paid(), 'userErrors' => []]];
            case 'orderUpdate':
                $this->note = $v['input']['note'] ?? $this->note;

                return [$op => ['order' => ['id' => 'x'], 'userErrors' => []]];
            case 'tagsAdd':
                $this->tags = array_values(array_unique([...$this->tags, ...$v['tags']]));

                return [$op => ['userErrors' => []]];
            case 'tagsRemove':
                $this->tags = array_values(array_diff($this->tags, $v['tags']));

                return [$op => ['userErrors' => []]];
            case 'productVariants':
                return ['productVariants' => ['nodes' => array_values(array_filter(array_map(fn (string $id): array => [
                    'id' => 'gid://shopify/ProductVariant/'.$id, 'title' => $this->variants[$id]['title'], 'sku' => $this->variants[$id]['sku'], 'product' => ['title' => $this->variants[$id]['product']],
                ], array_map(strval(...), array_keys($this->variants))), fn (array $n): bool => $v['query'] === 'sku:"'.$n['sku'].'"'))]];
            case 'products':
                $products = [];
                foreach ($this->variants as $id => $x) {
                    if ($v['query'] === 'title:"'.$x['product'].'"') {
                        $products[$x['product']]['title'] = $x['product'];
                        $products[$x['product']]['variants']['nodes'][] = ['id' => 'gid://shopify/ProductVariant/'.$id, 'title' => $x['title'], 'sku' => $x['sku']];
                    }
                }

                return ['products' => ['nodes' => array_values($products)]];
            case 'shopifyPlus':
                return ['shop' => ['plan' => ['shopifyPlus' => $this->plus]], 'order' => ['cancelledAt' => null, 'currencyCode' => 'EGP', 'presentmentCurrencyCode' => 'EGP', ...$this->paid()]];
            default:
                return [];
        }
    }

    private function touch(): void
    {
        $this->updatedAt = now()->toIso8601String();
    }

    private function calculated(): array
    {
        return ['id' => 'gid://shopify/CalculatedOrder/77', 'totalPriceSet' => self::money(self::sum($this->staged['lines']) + $this->staged['shipping'] - $this->staged['discount']), 'taxLines' => []];
    }

    private function paid(): array
    {
        return ['note' => $this->note, 'displayFinancialStatus' => $this->financial ?? ($this->received === 0 ? 'PENDING' : ($this->received >= $this->total() ? 'PAID' : 'PARTIALLY_PAID')), 'totalReceivedSet' => self::money($this->received), 'totalOutstandingSet' => self::money($this->total() - $this->received)];
    }

    /** @param array<string, array{quantity: int, price: int}> $lines */
    private static function sum(array $lines): int
    {
        return array_sum(array_map(fn (array $l): int => $l['quantity'] * $l['price'], $lines));
    }

    private static function amount(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }

    private static function money(int $minor): array
    {
        return ['shopMoney' => ['amount' => self::amount($minor)]];
    }

    private static function id(string $gid): string
    {
        return substr((string) strrchr($gid, '/'), 1);
    }
}
