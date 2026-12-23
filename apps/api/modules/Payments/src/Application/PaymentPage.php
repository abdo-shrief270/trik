<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use App\Support\Features\Features;
use Modules\Orders\Application\OrderReader;
use Modules\Payments\Infrastructure\Models\PaymentLink;

/**
 * The customer's payment page (A14, C2, C3): what a payment link's own page shows, found by the link's secret token
 * only (40 characters nobody can guess; only its hash is kept). Nothing personal: no name, phone, address or items, only the
 * shop, the order number and the money. Card details are never typed on Trik's pages: an open link answers with the
 * gateway's own checkout address. Call inside the link's workspace (AccountRouter::workspaceOfToken).
 *
 * Messages to the customer link to this page (`url()`, flag `customer_pages`); the gateway's address when it can't be shown.
 */
final class PaymentPage
{
    public function __construct(private readonly OrderReader $orders) {}

    /**
     * A link's token: made from its id with APP_KEY, so a reminder can name the page again without the token being kept.
     */
    public static function token(string $linkId): string
    {
        return self::tokens($linkId)[0];
    }

    /**
     * The address of the page for a message to the customer, or null when the page can't show this link: the pages or
     * payment links are off, the link is closed or has no checkout, or an earlier release made it (a token nobody kept).
     */
    public static function url(PaymentLink $link): ?string
    {
        $ws = $link->workspace_id;
        if ($link->status !== 'open' || $link->url === null || $link->token_hash === null || ! $link->expires_at->isFuture()
            || ! Features::enabled('customer_pages', $ws) || ! (Features::enabled('payment_links', $ws) || Features::enabled('deposit_links', $ws))) {
            return null;
        }
        foreach (self::tokens($link->id) as $token) {
            if (hash_equals($link->token_hash, hash('sha256', $token))) {
                return rtrim((string) config('app.frontend_url'), '/').'/pay/'.$token;
            }
        }

        return null;
    }

    /** @return non-empty-list<string> with today's APP_KEY first, then the previous ones (links made before a rotation) */
    private static function tokens(string $linkId): array
    {
        $keys = [(string) config('app.key'), ...array_values(array_filter((array) config('app.previous_keys', []), is_string(...)))];

        return array_map(fn (string $key): string => substr(hash_hmac('sha256', 'trik-payment-page|'.$linkId, $key), 0, 40), $keys);
    }

    /** @return array<string, mixed>|null null when no link has this token */
    public function present(string $token, string $storeName): ?array
    {
        if (preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }
        $link = PaymentLink::query()->where('token_hash', hash('sha256', $token))->first();
        $order = $link === null ? null : $this->orders->find($link->order_id);
        if ($link === null || $order === null) {
            return null;
        }
        $status = $link->status === 'open' && ! $link->expires_at->isFuture() ? 'expired' : $link->status;
        $settled = in_array($status, ['paid', 'refunded'], true);
        // what is still owed in cash at the door after this payment: only a deposit leaves something. The order's cash to
        // collect already has a paid deposit (and anything paid online since) taken off.
        $remaining = $link->purpose === 'deposit' ? max(0, $order->codAmount - ($settled ? 0 : $link->amount)) : 0;

        return [
            'status' => $status,
            'store' => $storeName,
            'order_number' => $order->number,
            'purpose' => $link->purpose,
            'amount' => $link->amount,
            'discount' => $link->discount,
            'currency' => $link->currency,
            // before this link's discount, paid or not (paying takes the discount off the order's total)
            'order_total' => $order->total + ($settled ? $link->discount : 0),
            'remaining_on_delivery' => $remaining,
            'expires_at' => $link->expires_at->toIso8601String(),
            'paid_at' => $settled ? $link->paid_at?->toIso8601String() : null,
            'paid_amount' => $settled ? $link->paid_amount : null,
            'checkout_url' => $status === 'open' ? $link->url : null,
        ];
    }
}
