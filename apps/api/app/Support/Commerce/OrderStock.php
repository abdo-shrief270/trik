<?php

declare(strict_types=1);

namespace App\Support\Commerce;

/**
 * Whether an order's goods are there, for modules outside Commerce (Confirmation, before a customer's yes counts; Selling's
 * stock check on the order page, #199). Bound to Commerce's OrderStockCheck.
 */
interface OrderStock
{
    /**
     * One entry per line of the order, in its order: the product it certainly is, and `short` only when the stock number
     * can be trusted and says that this order's quantity isn't there. No product, no stock number, an old one, or one that
     * doesn't say: never short.
     *
     * @return list<array{title: string, variant: string|null, quantity: int, short: bool}>
     */
    public function lines(string $orderId): array;
}
