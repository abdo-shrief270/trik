<?php

declare(strict_types=1);

namespace Modules\Selling\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Commerce\Application\Catalog\ProductCatalog;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ConversationReader;
use Modules\Selling\Domain\ShopperReply;
use Modules\Selling\Infrastructure\Models\Cart;
use Modules\Selling\Infrastructure\Models\SellingSettings;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Throwable;

/**
 * The customer's taps on selling buttons and list rows (ShopperReply), on the queue inside the workspace. The tap is
 * from the customer, so the 24-hour window is open: each gets a short answer.
 *
 *  - add: one more of the product in the conversation's cart, then the cart with "Confirm order"; a product with several
 *    variants first gets the list of variants; out of stock gets the stock-aware answer (#219);
 *  - notify: a back-in-stock alert with the customer's consent (#199);
 *  - checkout: places the order in that cart (#214, #218), only for the cart's own customer. A cart that can't be
 *    checked out (no address, a coupon that ran out…) stays open and the customer is told someone will follow up.
 */
final class ShopperReplies
{
    public function __construct(
        private readonly Carts $carts,
        private readonly Checkout $checkout,
        private readonly StockAlerts $alerts,
        private readonly ChatMessenger $messenger,
        private readonly CartMessages $cartMessages,
        private readonly ProductCatalog $catalog,
        private readonly ContactDirectory $contacts,
        private readonly ConversationReader $conversations,
        private readonly TenantContext $tenant,
    ) {}

    /** Applied taps are kept this long (a retry comes within minutes). */
    public const int TAP_DAYS = 7;

    /**
     * `$messageId`: the tap's inbound message. An "add" is applied once per message (selling_shopper_taps, written with
     * the cart change): the job is retried when its answer fails, and a retry must not add the item again.
     *
     * @return string what happened (logged by the job)
     */
    public function handle(ShopperReply $reply, string $fromPhone, ?string $messageId = null): string
    {
        $digits = PhoneNumber::fromString($fromPhone)->digits;
        $contactId = $this->contacts->idForPhone($digits);
        $conversation = $this->conversations->forPhone($digits);
        if ($contactId === null || $conversation === null) {
            return 'unknown-customer';
        }
        $language = SellingSettings::current()->language;

        return match ($reply->action) {
            'add' => $this->add($conversation['id'], $contactId, $reply->id, $reply->variantId, $language, $messageId),
            'notify' => $this->notify($contactId, $reply->id, $reply->variantId, $language),
            default => $this->checkout($contactId, $reply->id, (string) $reply->version, $language),
        };
    }

    private function add(string $conversationId, string $contactId, string $productId, ?string $variantId, string $language, ?string $messageId): string
    {
        $product = $this->catalog->find([$productId])[0] ?? null;
        if ($product === null) {
            return 'product-gone';
        }
        if ($variantId === null && count($product['variants']) > 1) {
            $list = StockReplies::variantList($product, $language);
            $this->messenger->sendIfOpen($contactId, $list !== null ? [$list] : StockReplies::outOfStock($product, null, $this->catalog->alternatives($productId), $language));

            return $list !== null ? 'variant-asked' : 'out-of-stock';
        }
        try {
            // the tap is recorded in the cart change's transaction: both happen, or neither
            $again = DB::transaction(function () use ($conversationId, $productId, $variantId, $messageId): bool {
                if ($messageId !== null && ! $this->recordTap($messageId, 'add')) {
                    return true; // a retry after the answer failed: the item is in the cart already
                }
                $this->carts->add($conversationId, $productId, $variantId, 1, 'customer', null);

                return false;
            });
        } catch (Problem $p) {
            if ($p->problemCode === 'out-of-stock') {
                $this->messenger->sendIfOpen($contactId, StockReplies::outOfStock($product, $variantId, $this->catalog->alternatives($productId), $language));

                return 'out-of-stock';
            }

            return 'refused:'.$p->problemCode;
        }
        $cart = $this->carts->open($conversationId);
        if ($cart !== null) {
            $summary = $this->carts->price($cart);
            $title = $product['title'];
            $this->messenger->sendIfOpen($contactId, [$this->cartMessages->summaryMessage($cart, $summary, (string) trans('selling::selling.added', ['title' => $title], $language))]);
        }

        return $again ? 'added-before' : 'added';
    }

    /** False when this message's tap was applied already; old taps are forgotten on the way. */
    private function recordTap(string $messageId, string $action): bool
    {
        $ws = $this->tenant->require();
        DB::table('selling_shopper_taps')->where('workspace_id', $ws)->where('created_at', '<', now()->subDays(self::TAP_DAYS))->delete();

        return DB::table('selling_shopper_taps')->insertOrIgnore(['workspace_id' => $ws, 'message_id' => $messageId, 'action' => $action, 'created_at' => now()]) === 1;
    }

    private function notify(string $contactId, string $productId, ?string $variantId, string $language): string
    {
        $product = $this->catalog->find([$productId])[0] ?? null;
        if ($product === null) {
            return 'product-gone';
        }
        try {
            $this->alerts->subscribe($contactId, $productId, $variantId, 'customer_tap', null);
        } catch (Problem $p) {
            if ($p->problemCode === 'in-stock') {
                $this->messenger->sendIfOpen($contactId, [StockReplies::productCard($product, $variantId, $language)]);
            }

            return 'refused:'.$p->problemCode;
        }
        $this->messenger->sendIfOpen($contactId, [new TextMessage((string) trans('selling::selling.subscribed', ['title' => $product['title']], $language))]);

        return 'subscribed';
    }

    private function checkout(string $contactId, string $cartId, string $version, string $language): string
    {
        /** @var Cart|null $cart */
        $cart = Cart::query()->whereKey($cartId)->first();
        // only the cart's own customer can place it; an old button of a closed cart does nothing
        if ($cart === null || $cart->contact_id !== $contactId) {
            return 'not-their-cart';
        }
        if ($cart->status !== 'open') {
            return 'cart-closed';
        }
        try {
            // only the cart the customer saw: an older summary's button places nothing
            ['number' => $number] = $this->checkout->checkout($cart->id, null, null, $version);
        } catch (Problem $p) {
            if ($p->problemCode === 'cart-changed') {
                $cart->refresh();
                $this->messenger->sendIfOpen($contactId, [$this->cartMessages->summaryMessage($cart, $this->carts->price($cart), (string) trans('selling::selling.cart_changed', [], $language))]);

                return 'cart-changed';
            }
            $problems = (array) ($p->extra['problems'] ?? []);
            $key = in_array('needs-address', $problems, true) || in_array('shipping-not-covered', $problems, true) ? 'needs_address' : 'cart_problem';
            $this->messenger->sendIfOpen($contactId, [new TextMessage((string) trans('selling::selling.'.$key, [], $language))]);

            return 'refused:'.$p->problemCode;
        } catch (Throwable $e) {
            report($e);

            return 'failed';
        }
        if (! SellingSettings::current()->receipts_enabled) {
            $this->messenger->sendIfOpen($contactId, [new TextMessage((string) trans('selling::selling.order_placed', ['number' => $number], $language))]);
        }

        return 'ordered';
    }
}
