<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Selling\Domain\ShopperReply;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\Selling\Infrastructure\Models\StockAlert;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\ListMessage;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Stock-aware replies (#219): is it in stock, how many, and what to offer instead. The reply a customer gets: in stock,
 * the product with "Add to cart"; out of stock, the news with "Notify me" (#199) and up to three in-stock alternatives
 * as a list whose rows add to the cart.
 *
 * @phpstan-import-type Row from ProductCatalog
 */
final class StockReplies
{
    public function __construct(private readonly ProductCatalog $catalog, private readonly ChatMessenger $messenger, private readonly Carts $carts) {}

    /**
     * @return array{product_id: string, variant_id: string|null, in_stock: bool, stock: int|null, variants: list<array{id: string, title: string, stock: int|null, in_stock: bool}>, alternatives: list<array<string, mixed>>, waiting_alerts: int}
     */
    public function availability(string $productId, ?string $variantId): array
    {
        $product = $this->catalog->find([$productId])[0] ?? throw Problem::notFound();
        if ($variantId !== null && ProductCatalog::variant($product, $variantId) === null) {
            throw Problem::invalid(['variant_id' => ['This product has no such variant.']]);
        }
        $stock = ProductCatalog::stockOf($product, $variantId);
        $inStock = $stock === null || $stock > 0;

        return [
            'product_id' => $product['id'], 'variant_id' => $variantId, 'in_stock' => $inStock, 'stock' => $stock,
            'variants' => array_map(fn (array $v): array => ['id' => $v['id'], 'title' => $v['title'], 'stock' => $v['stock'], 'in_stock' => $v['stock'] === null || $v['stock'] > 0], $product['variants']),
            'alternatives' => $inStock ? [] : self::brief($this->catalog->alternatives($product['id'])),
            'waiting_alerts' => StockAlert::query()->where('product_id', $product['id'])->where('status', 'waiting')->count(),
        ];
    }

    /**
     * Sends the customer the stock-aware answer about a product (an agent's button in the inbox).
     *
     * @return array{in_stock: bool, message_ids: list<string>, alternatives: list<array<string, mixed>>}
     */
    public function reply(string $conversationId, string $productId, ?string $variantId, ?string $actorId): array
    {
        $contactId = $this->carts->contactOf($conversationId);
        $a = $this->availability($productId, $variantId);
        $product = $this->catalog->find([$productId])[0] ?? throw Problem::notFound();
        $language = SellingSettings::current()->language;
        $messages = $a['in_stock']
            ? [self::productCard($product, $variantId, $language)]
            : self::outOfStock($product, $variantId, $this->catalog->alternatives($product['id']), $language);

        return ['in_stock' => $a['in_stock'], 'message_ids' => $this->messenger->sendOrFail($contactId, $messages, $actorId), 'alternatives' => $a['alternatives']];
    }

    /**
     * A product with its price and an "Add to cart" button. The picture as the header: the product's own image in Trik's
     * files (`media_id`, a built-in product's picture: uploaded by the send job after its scan) when it has one, else
     * its https image link.
     *
     * @param  Row  $product
     */
    public static function productCard(array $product, ?string $variantId, string $language, ?string $body = null): ButtonsMessage
    {
        $variant = $variantId === null ? null : ProductCatalog::variant($product, $variantId);
        $title = $product['title'].($variant !== null && $variant['title'] !== '' ? ' — '.$variant['title'] : '');
        $price = ProductCatalog::priceOf($product, $variantId);
        $text = $body ?? trans('selling::selling.in_stock', ['title' => $title, 'price' => $price === null ? '—' : WorkspaceLocale::money($price, $product['currency'] ?? 'EGP', $language)], $language);
        if ($body === null && $product['description'] !== null && trim($product['description']) !== '') {
            $text .= "\n\n".trim($product['description']);
        }
        $file = $product['media_id'];
        $image = $file === null && $product['image_url'] !== null && str_starts_with($product['image_url'], 'https://') ? $product['image_url'] : null;

        return new ButtonsMessage(mb_substr($text, 0, 1024), [ShopperReply::add($product['id'], $variantId) => (string) trans('selling::selling.add_to_cart', [], $language)], null, null, $image, $file);
    }

    /**
     * @param  Row  $product
     * @param  list<Row>  $alternatives
     * @return list<OutgoingMessage>
     */
    public static function outOfStock(array $product, ?string $variantId, array $alternatives, string $language): array
    {
        $variant = $variantId === null ? null : ProductCatalog::variant($product, $variantId);
        $title = $product['title'].($variant !== null && $variant['title'] !== '' ? ' — '.$variant['title'] : '');
        $messages = [new ButtonsMessage(
            mb_substr((string) trans('selling::selling.out_of_stock', ['title' => $title], $language), 0, 1024),
            [ShopperReply::notify($product['id'], $variantId) => (string) trans('selling::selling.notify_me', [], $language)],
        )];
        $list = self::productList($alternatives, (string) trans('selling::selling.alternatives', [], $language), (string) trans('selling::selling.you_may_like', [], $language), $language);
        if ($list !== null) {
            $messages[] = $list;
        }

        return $messages;
    }

    /**
     * Products as a WhatsApp list (#213): up to 10 rows, each adding the product to the cart when tapped; products out of
     * stock or without a price are left out. Null when nothing is left to show.
     *
     * @param  list<Row>  $products
     */
    public static function productList(array $products, string $body, ?string $sectionTitle, string $language, ?string $header = null, ?string $footer = null): ?ListMessage
    {
        $rows = [];
        foreach ($products as $p) {
            $stock = ProductCatalog::stockOf($p, null);
            if (($stock !== null && $stock <= 0) || $p['price'] === null) {
                continue;
            }
            $rows[] = [
                'id' => ShopperReply::add($p['id']),
                'title' => self::cut($p['title'], 24),
                'description' => self::cut(WorkspaceLocale::money($p['price'], $p['currency'] ?? 'EGP', $language).($p['description'] !== null ? ' · '.$p['description'] : ''), 72),
            ];
            if (count($rows) === ListMessage::MAX_ROWS) {
                break;
            }
        }
        if ($rows === []) {
            return null;
        }

        return new ListMessage(mb_substr($body, 0, 4096), (string) trans('selling::selling.choose', [], $language), [['title' => $sectionTitle === null ? null : self::cut($sectionTitle, 24), 'rows' => $rows]], $header === null ? null : self::cut($header, 60), $footer === null ? null : self::cut($footer, 60));
    }

    /**
     * The variants of a product to choose from (a tap on a product with several): rows add that variant.
     *
     * @param  Row  $product
     */
    public static function variantList(array $product, string $language): ?ListMessage
    {
        $rows = [];
        foreach ($product['variants'] as $v) {
            if ($v['stock'] !== null && $v['stock'] <= 0) {
                continue;
            }
            $price = $v['price'] ?? $product['price'];
            $rows[] = ['id' => ShopperReply::add($product['id'], $v['id']), 'title' => self::cut($v['title'] !== '' ? $v['title'] : $product['title'], 24),
                'description' => $price === null ? null : WorkspaceLocale::money($price, $product['currency'] ?? 'EGP', $language)];
            if (count($rows) === ListMessage::MAX_ROWS) {
                break;
            }
        }

        return $rows === [] ? null : new ListMessage(
            mb_substr((string) trans('selling::selling.choose_variant', ['title' => $product['title']], $language), 0, 4096),
            (string) trans('selling::selling.choose', [], $language),
            [['title' => self::cut((string) trans('selling::selling.variants', [], $language), 24), 'rows' => $rows]],
        );
    }

    /**
     * What a person sees of an alternative.
     *
     * @param  list<Row>  $rows
     * @return list<array{id: string, title: string, price: int|null, currency: string, stock: int|null, image_url: string|null}>
     */
    public static function brief(array $rows): array
    {
        return array_map(fn (array $p): array => ['id' => $p['id'], 'title' => $p['title'], 'price' => $p['price'], 'currency' => $p['currency'] ?? 'EGP', 'stock' => $p['stock'], 'image_url' => $p['image_url']], $rows);
    }

    private static function cut(string $text, int $max): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) <= $max ? ($text === '' ? '—' : $text) : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}
