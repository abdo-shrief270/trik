<?php

declare(strict_types=1);

use Modules\Selling\Domain\DiscountKind;
use Modules\Selling\Domain\ShippingFee;
use Modules\Selling\Domain\ShopperReply;

it('reads only well-formed selling taps', function (): void {
    $p = '0193f6b2-7c1a-7d3e-9f00-1234567890ab';
    expect(ShopperReply::parse(ShopperReply::add($p))?->action)->toBe('add')
        ->and(ShopperReply::parse(ShopperReply::add($p, '4411'))?->variantId)->toBe('4411')
        ->and(ShopperReply::parse(ShopperReply::notify($p))?->action)->toBe('notify')
        ->and(ShopperReply::parse(ShopperReply::checkout($p, '0123456789abcdef'))?->id)->toBe($p)
        ->and(ShopperReply::parse(ShopperReply::checkout($p, '0123456789abcdef'))?->version)->toBe('0123456789abcdef')
        // a checkout names the cart's version: without it (or with something else) the tap is not ours
        ->and(ShopperReply::parse('trik:s1:checkout:'.$p))->toBeNull()
        ->and(ShopperReply::parse('trik:s1:checkout:'.$p.':x'))->toBeNull()
        ->and(ShopperReply::parse('trik:s1:add:not-a-uuid'))->toBeNull()
        ->and(ShopperReply::parse('trik:s1:delete:'.$p))->toBeNull()
        ->and(ShopperReply::parse('trik:c1:confirm:'.$p))->toBeNull()
        ->and(ShopperReply::parse("trik:s1:add:{$p}:a b"))->toBeNull()
        ->and(ShopperReply::parse(null))->toBeNull()
        ->and(mb_strlen(ShopperReply::add($p, str_repeat('v', 64))))->toBeLessThanOrEqual(200);
});

it('computes the delivery fee by weight with a free threshold', function (): void {
    expect(ShippingFee::of(5000, 1000, 1000, null, 1000, 0))->toBe(5000)
        ->and(ShippingFee::of(5000, 1000, 1000, null, 1001, 0))->toBe(6000)
        ->and(ShippingFee::of(5000, 1000, 1000, null, 3000, 0))->toBe(7000)
        ->and(ShippingFee::of(5000, 0, 0, 100000, 5000, 100000))->toBe(0)
        ->and(ShippingFee::of(5000, 0, 0, 100000, 5000, 99999))->toBe(5000);
});

it('takes discounts off the subtotal, capped and never more than it', function (): void {
    expect(DiscountKind::Percent->amount(10, null, 70000))->toBe(7000)
        ->and(DiscountKind::Percent->amount(10, 5000, 70000))->toBe(5000)
        ->and(DiscountKind::Percent->amount(33, null, 101))->toBe(33)
        ->and(DiscountKind::Fixed->amount(90000, null, 70000))->toBe(70000)
        ->and(DiscountKind::FreeShipping->amount(100, null, 70000))->toBe(0);
});
