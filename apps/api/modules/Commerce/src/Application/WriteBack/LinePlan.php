<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\WriteBack;

use Modules\Orders\Domain\OrderLines;

/**
 * What to do to a store's lines so that they become the agreed ones: a new quantity per existing line (0 removes it), and
 * the lines to add. A line both have stays as it is, with the store's own id, price and stock.
 *
 * @phpstan-type StoreLine array{id: string, title: string, variant: string|null, sku: string|null, quantity: int}
 * @phpstan-type AgreedLine array{title: string, variant: string|null, sku: string|null, quantity: int, unit_price: int, external_id: string|null}
 */
final readonly class LinePlan
{
    /**
     * @param  array<string, int>  $quantities  store line id => the quantity it gets
     * @param  list<AgreedLine>  $add
     * @param  array<string, AgreedLine>  $agreed  store line id => the agreed line it stands for
     */
    private function __construct(public array $quantities, public array $add, public array $agreed) {}

    /**
     * @param  list<StoreLine>  $store
     * @param  list<AgreedLine>  $lines
     */
    public static function of(array $store, array $lines): self
    {
        $quantities = array_fill_keys(array_column($store, 'id'), 0);
        $agreed = [];
        $add = [];
        foreach (self::merged($lines) as $line) {
            $left = $line['quantity'];
            $first = null;
            foreach ($store as $s) {
                if ($left === 0) {
                    break; // the next one of the same goods is another agreed line's (a second one as a gift)
                }
                if (isset($agreed[$s['id']]) || ! OrderLines::match($line, $s)) {
                    continue;
                }
                $first ??= $s['id'];
                $take = min($left, $s['quantity']);
                $quantities[$s['id']] = $take;
                $agreed[$s['id']] = $line;
                $left -= $take;
            }
            if ($first !== null) {
                $quantities[$first] += $left;
            } else {
                $add[] = $line;
            }
        }

        return new self($quantities, $add, $agreed);
    }

    /**
     * The same goods written on two lines become one.
     *
     * @param  list<AgreedLine>  $lines
     * @return list<AgreedLine>
     */
    private static function merged(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            foreach ($out as $i => $o) {
                if ($o['unit_price'] === $line['unit_price'] && OrderLines::match($o, $line)) {
                    $out[$i]['quantity'] += $line['quantity'];

                    continue 2;
                }
            }
            $out[] = $line;
        }

        return $out;
    }
}
