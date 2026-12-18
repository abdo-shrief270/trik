<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/** One order's profit and its parts, in the workspace's currency (minor units). */
final readonly class ProfitBreakdown
{
    /** @param list<string> $missing inputs not entered (product_cost, shipping_cost, cod_fee, payment_fee, fx_rate) */
    public function __construct(
        public string $outcome,
        public int $revenue,
        public int $productCost,
        public int $shippingCost,
        public int $returnCost,
        public int $codFee,
        public int $paymentFee,
        public int $messageCost,
        public int $adCost,
        public array $missing,
    ) {}

    public function costs(): int
    {
        return $this->productCost + $this->shippingCost + $this->returnCost + $this->codFee + $this->paymentFee + $this->messageCost + $this->adCost;
    }

    public function profit(): int
    {
        return $this->revenue - $this->costs();
    }

    /** Estimated until the order is final (delivered, refused or cancelled) and every cost is entered. */
    public function estimated(): bool
    {
        return $this->outcome === 'open' || $this->missing !== [];
    }

    /** @return array<string, int> the parts by name */
    public function parts(): array
    {
        return [
            'revenue' => $this->revenue, 'product_cost' => $this->productCost, 'shipping_cost' => $this->shippingCost,
            'return_cost' => $this->returnCost, 'cod_fee' => $this->codFee, 'payment_fee' => $this->paymentFee,
            'message_cost' => $this->messageCost, 'ad_cost' => $this->adCost,
        ];
    }
}
