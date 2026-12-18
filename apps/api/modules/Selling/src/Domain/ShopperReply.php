<?php

declare(strict_types=1);

namespace Modules\Selling\Domain;

/**
 * What a customer's tap on a Trik selling button or list row means. The id is set by Trik when it sends the message:
 *
 *   trik:s1:add:<product id>[:<variant id>]      add one to the conversation's cart (product cards and lists, #213)
 *   trik:s1:notify:<product id>[:<variant id>]   tell me when it is back in stock (#199): the customer's consent
 *   trik:s1:checkout:<cart id>                   place the order in this cart (one-tap re-order and checkout, #214, #218)
 *
 * Row ids are at most 200 characters (WhatsApp); a variant id is at most 64.
 */
final readonly class ShopperReply
{
    public const PREFIX = 'trik:s1:';

    private function __construct(public string $action, public string $id, public ?string $variantId) {}

    public static function add(string $productId, ?string $variantId = null): string
    {
        return self::PREFIX.'add:'.$productId.($variantId !== null ? ':'.$variantId : '');
    }

    public static function notify(string $productId, ?string $variantId = null): string
    {
        return self::PREFIX.'notify:'.$productId.($variantId !== null ? ':'.$variantId : '');
    }

    public static function checkout(string $cartId): string
    {
        return self::PREFIX.'checkout:'.$cartId;
    }

    /** Null when the payload is not one of ours (or malformed). */
    public static function parse(?string $payload): ?self
    {
        if ($payload === null || preg_match('/^trik:s1:(add|notify|checkout):([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?::([A-Za-z0-9_.\-]{1,64}))?$/', $payload, $m) !== 1) {
            return null;
        }
        $variant = $m[3] ?? null;
        if ($m[1] === 'checkout' && $variant !== null) {
            return null;
        }

        return new self($m[1], $m[2], $variant);
    }
}
