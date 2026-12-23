<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Orders\Infrastructure\Models\OrderItem;
use Modules\WhatsApp\Application\NumberDirectory;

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
    public function __construct(private readonly NumberDirectory $numbers) {}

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
            'steps' => $this->steps($order),
            'whatsapp_url' => $this->whatsAppUrl($order->number),
        ];
    }

    /**
     * When each step happened (C1), in order: placed, confirmed, shipped, out for delivery, delivered; a step not reached
     * yet has `at: null`. A cancelled or returned order ends with that step instead of the ones it never reached. The
     * courier's steps come from the order's delivery timeline (the first time each status was seen; one query on
     * `orders_events_order_idx`).
     *
     * @return list<array{key: string, at: string|null}>
     */
    private function steps(Order $order): array
    {
        /** @var array<string, string> $firstSeen delivery status => the first time it was recorded */
        $firstSeen = [];
        foreach (DB::select("select data->>'status' as status, min(created_at) as at from orders_events where order_id = ? and type = 'delivery_status' group by 1", [$order->id]) as $r) {
            if (is_string($r->status)) {
                $firstSeen[$r->status] = (string) $r->at;
            }
        }
        $iso = fn (mixed $at): ?string => $at === null ? null : Carbon::parse($at)->toIso8601String();
        $shipped = $order->shipped_at ?? $firstSeen[DeliveryStatus::PickedUp->value] ?? $firstSeen[DeliveryStatus::InTransit->value] ?? null;
        $out = $firstSeen[DeliveryStatus::OutForDelivery->value] ?? null;
        if ($out === null && $order->delivery_status === DeliveryStatus::OutForDelivery) {
            $out = $order->delivery_status_at;
        }

        $steps = [
            ['key' => 'placed', 'at' => $iso($order->placed_at)],
            ['key' => 'confirmed', 'at' => $iso($order->confirmed_at)],
            ['key' => 'shipped', 'at' => $iso($shipped)],
            ['key' => 'out_for_delivery', 'at' => $iso($out)],
            ['key' => 'delivered', 'at' => $iso($order->delivered_at)],
        ];
        $end = $order->cancelled_at !== null ? ['key' => 'cancelled', 'at' => $iso($order->cancelled_at)]
            : ($order->returned_at !== null ? ['key' => 'returned', 'at' => $iso($order->returned_at)] : null);
        if ($end !== null) {
            $steps = [...array_values(array_filter($steps, fn (array $s): bool => $s['at'] !== null && $s['key'] !== 'delivered')), $end];
        }

        return $steps;
    }

    /** The shop's WhatsApp chat (wa.me, its first connected number; never a number from the request), or null. */
    private function whatsAppUrl(string $orderNumber): ?string
    {
        $id = $this->numbers->defaultNumberId();
        $digits = $id === null ? null : $this->numbers->phoneDigits($id);

        return $digits === null ? null : 'https://wa.me/'.$digits.'?text='.rawurlencode($orderNumber);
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
