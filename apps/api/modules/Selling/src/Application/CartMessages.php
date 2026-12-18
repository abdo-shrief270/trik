<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use Modules\Commerce\Application\Catalog\CheckoutLinks;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Selling\Domain\ShopperReply;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\WhatsApp\Domain\Messages\ButtonsMessage;
use Modules\WhatsApp\Domain\Messages\CtaUrlMessage;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The cart, told to the customer (#214, #218): its lines and total with a "Confirm order" button that places the order
 * in one tap (guided checkout), or a link to the connected store's checkout, pre-filled with the cart.
 */
final class CartMessages
{
    public function __construct(
        private readonly Carts $carts,
        private readonly ChatMessenger $messenger,
        private readonly ProductCatalog $catalog,
        private readonly CheckoutLinks $links,
    ) {}

    /** @return array{message_ids: list<string>, summary: array<string, mixed>} */
    public function sendSummary(string $conversationId, ?string $actorId, ?string $intro = null): array
    {
        $cart = $this->carts->open($conversationId) ?? throw Problem::notFound('cart-not-found', 'This conversation has no open cart.');
        $summary = $this->carts->price($cart);
        if ($summary['lines'] === []) {
            throw Problem::conflict('cart-empty', 'The cart is empty.');
        }
        $ids = $this->messenger->sendOrFail($cart->contact_id, [$this->summaryMessage($cart, $summary, $intro)], $actorId);

        return ['message_ids' => $ids, 'summary' => $summary];
    }

    /**
     * @param  array<string, mixed>  $summary  Carts::price()
     */
    public function summaryMessage(Cart $cart, array $summary, ?string $intro = null): ButtonsMessage
    {
        $language = SellingSettings::current()->language;

        return new ButtonsMessage(self::summaryText($summary, $language, $intro), [ShopperReply::checkout($cart->id, Carts::fingerprint($summary)) => (string) trans('selling::selling.confirm_order', [], $language)]);
    }

    /**
     * A link to the connected store's checkout with this cart in it (Shopify cart permalink, WooCommerce add-to-cart).
     *
     * @return array{url: string, message_ids: list<string>}
     */
    public function checkoutLink(string $conversationId, bool $send, ?string $actorId): array
    {
        if (! SellingSettings::current()->checkout_links_enabled) {
            throw Problem::conflict('checkout-links-disabled', 'Checkout links are turned off in the selling settings.');
        }
        $cart = $this->carts->open($conversationId) ?? throw Problem::notFound('cart-not-found', 'This conversation has no open cart.');
        $products = [];
        foreach ($this->catalog->find(array_values(array_unique(array_map(fn (array $l): string => $l['product_id'], $cart->items)))) as $p) {
            $products[$p['id']] = $p;
        }
        $lines = [];
        foreach ($cart->items as $l) {
            $p = $products[$l['product_id']] ?? throw Problem::conflict('cart-not-ready', 'Some products in the cart are no longer for sale.');
            $lines[] = ['product' => $p, 'variant_id' => $l['variant_id'] ?? null, 'quantity' => (int) $l['quantity']];
        }
        $link = $this->links->forLines($lines);
        if ($link['url'] === null) {
            throw Problem::unprocessable((string) $link['reason'], match ($link['reason']) {
                'cart-empty' => 'The cart is empty.',
                'store-not-connected' => 'The store these products come from is not connected any more.',
                'variant-required' => 'Choose a variant for each product first.',
                default => 'A checkout link needs every product from the same Shopify store (or a single WooCommerce product). Use the in-chat checkout instead.',
            });
        }
        $ids = [];
        if ($send) {
            $language = SellingSettings::current()->language;
            $summary = $this->carts->price($cart);
            $ids = $this->messenger->sendOrFail($cart->contact_id, [new CtaUrlMessage(
                mb_substr(self::summaryText($summary, $language, null), 0, 1024),
                (string) trans('selling::selling.confirm_order', [], $language),
                $link['url'],
            )], $actorId);
        }

        return ['url' => $link['url'], 'message_ids' => $ids];
    }

    /** @param array<string, mixed> $summary */
    public static function summaryText(array $summary, string $language, ?string $intro): string
    {
        $currency = (string) ($summary['currency'] ?? 'EGP');
        $money = fn (int $minor): string => WorkspaceLocale::money($minor, $currency, $language);
        $t = fn (string $key, array $vars = []): string => (string) trans('selling::selling.'.$key, $vars, $language);
        $out = [];
        if ($intro !== null) {
            $out[] = $intro;
        }
        $out[] = $t('cart_title');
        /** @var list<array<string, mixed>> $lines */
        $lines = $summary['lines'] ?? [];
        foreach ($lines as $l) {
            if (! ($l['available'] ?? false)) {
                continue;
            }
            $title = (string) $l['title'].(is_string($l['variant_title'] ?? null) && $l['variant_title'] !== '' ? ' ('.$l['variant_title'].')' : '');
            $out[] = $t('cart_line', ['quantity' => (int) $l['quantity'], 'title' => $title, 'total' => $money((int) $l['total'])]);
        }
        /** @var array{amount: int} $discount */
        $discount = $summary['discount'];
        /** @var array{quoted: bool, fee: int, min_days: int|null, max_days: int|null} $shipping */
        $shipping = $summary['shipping'];
        $out[] = '';
        $out[] = $t('subtotal', ['amount' => $money((int) $summary['subtotal'])]);
        if ($discount['amount'] > 0) {
            $out[] = $t('discount', ['amount' => $money($discount['amount'])]);
        }
        if ($shipping['quoted']) {
            $out[] = $shipping['fee'] > 0 ? $t('shipping', ['amount' => $money($shipping['fee'])]) : $t('shipping_free');
            if ($shipping['min_days'] !== null && $shipping['max_days'] !== null) {
                $out[] = $t('shipping_days', ['min' => $shipping['min_days'], 'max' => $shipping['max_days']]);
            }
        }
        $out[] = $t('total', ['amount' => $money((int) $summary['total'])]);
        $text = implode("\n", $out);

        return mb_strlen($text) <= 1024 ? $text : mb_substr($text, 0, 1023).'…';
    }
}
