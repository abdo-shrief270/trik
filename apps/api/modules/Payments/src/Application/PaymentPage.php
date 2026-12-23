<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use Modules\Orders\Application\OrderReader;
use Modules\Payments\Infrastructure\Models\PaymentLink;

/**
 * The customer's payment page (A14, C2, C3): what a payment link's own page shows, found by the link's secret token
 * only (40 random characters; only its hash is kept). Nothing personal: no name, phone, address or items, only the
 * shop, the order number and the money. Card details are never typed on Trik's pages: an open link answers with the
 * gateway's own checkout address. Call inside the link's workspace (AccountRouter::workspaceOfToken).
 */
final class PaymentPage
{
    public function __construct(private readonly OrderReader $orders) {}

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
