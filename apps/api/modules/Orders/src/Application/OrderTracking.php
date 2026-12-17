<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderItem;

/**
 * The order-tracking page's data (#289): a signed token per order (no expiry; it names the workspace, so the request
 * finds the shard before any workspace is active) and what the customer may see through it, which is only what they
 * already know from their own order: its number, status and where the parcel is, the items and the total. Never the
 * phone, the name or the address (a token forwarded or leaked shows nothing personal), nor notes or risk.
 *
 * Token: base64url(workspace uuid · order uuid · first 12 bytes of HMAC-SHA256 over both), keyed from APP_KEY (the
 * previous keys verify too, so a key rotation doesn't break links already sent).
 */
final class OrderTracking
{
    public static function token(string $orderId, ?string $workspaceId = null): string
    {
        $workspaceId ??= app(TenantContext::class)->require();
        $ids = self::bytes($workspaceId).self::bytes($orderId);

        return rtrim(strtr(base64_encode($ids.substr(hash_hmac('sha256', $ids, self::keys()[0], true), 0, 12)), '+/', '-_'), '=');
    }

    /** @return array{workspace_id: string, order_id: string}|null */
    public static function read(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{59}$/', $token) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        // one spelling per token: the last character's two spare bits must be zero (no look-alike tokens)
        if ($raw === false || strlen($raw) !== 44 || rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') !== $token) {
            return null;
        }
        $ids = substr($raw, 0, 32);
        $mac = substr($raw, 32);
        foreach (self::keys() as $key) {
            if (hash_equals(substr(hash_hmac('sha256', $ids, $key, true), 0, 12), $mac)) {
                return ['workspace_id' => self::uuid(substr($ids, 0, 16)), 'order_id' => self::uuid(substr($ids, 16))];
            }
        }

        return null;
    }

    /**
     * What the tracking page shows. Call inside the order's workspace.
     *
     * @return array<string, mixed>|null
     */
    public function present(string $orderId, string $storeName): ?array
    {
        $order = Order::query()->with('items')->find($orderId);
        if ($order === null) {
            return null;
        }

        return [
            'number' => $order->number, 'status' => $order->status->value, 'store' => $storeName,
            'delivery_status' => $order->delivery_status?->value, 'courier' => $order->courier, 'tracking_number' => $order->tracking_number,
            'tracking_url' => $order->tracking_url, 'total' => $order->total, 'currency' => $order->currency, 'payment_method' => $order->payment_method,
            'items' => $order->items->map(fn (OrderItem $i): array => ['title' => $i->title, 'variant' => $i->variant, 'quantity' => $i->quantity])->values()->all(),
            'placed_at' => $order->placed_at->toIso8601String(), 'delivered_at' => $order->delivered_at?->toIso8601String(),
        ];
    }

    /** @return non-empty-list<string> */
    private static function keys(): array
    {
        $keys = [];
        foreach ([config('app.key'), ...(array) config('app.previous_keys', [])] as $k) {
            if (is_string($k) && $k !== '') {
                $keys[] = hash_hmac('sha256', 'trik-order-tracking', $k, true);
            }
        }

        return $keys === [] ? [hash('sha256', 'trik-order-tracking', true)] : $keys;
    }

    private static function bytes(string $uuid): string
    {
        return (string) hex2bin(str_replace('-', '', $uuid));
    }

    private static function uuid(string $bytes): string
    {
        $h = bin2hex($bytes);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
    }
}
