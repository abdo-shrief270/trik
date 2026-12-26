<?php

declare(strict_types=1);

use Modules\Orders\Domain\OrderLines;

$line = fn (string $title, ?string $variant, ?string $sku, int $quantity = 1): array => ['title' => $title, 'variant' => $variant, 'sku' => $sku, 'quantity' => $quantity];

it('knows the same goods written two ways, and never takes one size for another', function (array $a, array $b, bool $same) use ($line): void {
    expect(OrderLines::match($line(...$a), $line(...$b)))->toBe($same)->and(OrderLines::match($line(...$b), $line(...$a)))->toBe($same);
})->with([
    'spacing' => [['فستان', 'L/أزرق', 'D-1'], ['فستان صيفي', 'L / أزرق', 'd-1'], true],
    'the attribute\'s name' => [['Abaya', 'L', 'AB-L'], ['Abaya - L', 'Size: L', 'AB-L'], true],
    'XL is not L' => [['Abaya', 'XL', 'AB'], ['Abaya', 'L', 'AB'], false],
    'one SKU for every size, one of them two sizes wide' => [['Abaya', 'M', 'AB'], ['Abaya', 'M-L', 'AB'], false],
    'half of a variant' => [['Abaya', 'L', 'AB'], ['Abaya', 'L / Blue', 'AB'], false],
    'the attributes named, in another order' => [['Abaya', 'L / Dark blue', 'AB'], ['Abaya', 'Color: Dark blue · Size: L', 'AB'], true],
    'one SKU for every size' => [['Abaya', 'M', 'AB'], ['Abaya', 'L', 'AB'], false],
    'a size and none' => [['Abaya', null, 'AB'], ['Abaya', 'L', 'AB'], false],
    'no SKU: the title' => [['حزام جلد', null, null], ['حزام جلد', 'Default Title', 'B-1'], true],
    'no SKU: exactly the size' => [['Abaya', 'L', null], ['Abaya', 'L / Blue', 'AB'], false],
    'another SKU' => [['Abaya', 'L', 'AB-1'], ['Abaya', 'L', 'AB-2'], false],
]);

it('compares the goods, not how they are split into lines', function () use ($line): void {
    expect(OrderLines::same([$line('A', null, 'a', 3), $line('B', null, 'b')], [$line('B', null, 'b'), $line('A', null, 'a'), $line('A', null, 'a', 2)]))->toBeTrue()
        ->and(OrderLines::same([$line('A', null, 'a', 3)], [$line('A', null, 'a', 2)]))->toBeFalse()
        ->and(OrderLines::same([$line('A', null, 'a')], [$line('A', null, 'a'), $line('B', null, 'b')]))->toBeFalse();
});
