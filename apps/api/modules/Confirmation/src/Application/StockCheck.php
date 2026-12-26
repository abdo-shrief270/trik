<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Commerce\OrderStock;
use App\Support\Tenancy\TenantContext;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\OrderSnapshot;

/**
 * Nobody confirms what isn't there (#199): what of an order its stock doesn't cover, asked when the customer says yes.
 * Behind `order_checks` and the seller's `checks.stock` (on). An order a person sold knowing that (`stock_accepted_at`,
 * the order form; or a reminder the team sent after the check stopped it) isn't asked about again.
 */
final class StockCheck
{
    public function __construct(private readonly OrderStock $stock, private readonly TenantContext $tenant) {}

    /** @return list<array{title: string, variant: string|null, quantity: int}> empty: all there, or nobody can say */
    public function missing(OrderSnapshot $order): array
    {
        if ($order->stockAccepted || ! EnsureFeatureEnabled::enabled('order_checks', $this->tenant->require())
            || ! (bool) ConfirmationSettings::current()->section('checks')['stock']) {
            return [];
        }

        return array_values(array_map(
            fn (array $l): array => ['title' => $l['title'], 'variant' => $l['variant'], 'quantity' => $l['quantity']],
            array_filter($this->stock->lines($order->id), fn (array $l): bool => $l['short']),
        ));
    }
}
