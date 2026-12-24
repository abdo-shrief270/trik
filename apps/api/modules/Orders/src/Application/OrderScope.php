<?php

declare(strict_types=1);

namespace Modules\Orders\Application;

/**
 * The orders of one store, for the counts and lists a store may see of itself. The store's module says which external
 * ids are its own (a subquery with its bindings: SQL written in code, never from a request); row-level security still limits everything to
 * the workspace.
 */
final readonly class OrderScope
{
    /**
     * @param  literal-string  $externalIds
     * @param  list<mixed>  $bindings
     */
    public function __construct(private string $source, private string $externalIds, private array $bindings) {}

    /**
     * @param  literal-string  $table  orders_orders or its alias in the query
     * @return array{0: literal-string, 1: list<mixed>} a condition and its bindings
     */
    public function sql(string $table = 'orders_orders'): array
    {
        return ["{$table}.source = ? and {$table}.external_id in ({$this->externalIds})", [$this->source, ...$this->bindings]];
    }
}
