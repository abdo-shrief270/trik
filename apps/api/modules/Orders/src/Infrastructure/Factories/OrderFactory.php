<?php

declare(strict_types=1);

namespace Modules\Orders\Infrastructure\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\Platform\Application\Demo\EgyptianFake;

/**
 * A made-up cash-on-delivery order from an Egyptian store (#93): money in piastres, the customer as a contact with the
 * same phone and name. Create inside a workspace. Rows only: no timeline, items or events (use RecordOrder for those).
 *
 * @extends Factory<Order>
 */
final class OrderFactory extends Factory
{
    protected $model = Order::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $product = EgyptianFake::product();
        $quantity = random_int(1, 3);
        $subtotal = $product['price'] * $quantity;
        $shipping = [4000, 5000, 6000, 7500][array_rand([4000, 5000, 6000, 7500])];

        return [
            'customer_phone' => EgyptianFake::mobile(),
            'customer_name' => EgyptianFake::name(),
            // the customer's contact, through the Contacts module (created when new, like a real order's)
            'contact_id' => fn (array $attributes): string => app(ContactDirectory::class)->resolve([(string) $attributes['customer_phone'] => (string) $attributes['customer_name']])[(string) $attributes['customer_phone']],
            'source' => OrderSource::Shopify,
            'external_id' => (string) random_int(1_000_000, 9_999_999),
            'number' => (string) fake()->unique()->numberBetween(1001, 999_999),
            'status' => OrderStatus::New,
            'payment_method' => 'cod',
            'currency' => 'EGP',
            'subtotal' => $subtotal,
            'shipping' => $shipping,
            'discount' => 0,
            'total' => $subtotal + $shipping,
            'cod_amount' => $subtotal + $shipping,
            'address' => EgyptianFake::address(),
            'placed_at' => now()->subMinutes(random_int(5, 60 * 24 * 14)),
        ];
    }

    public function confirmed(): self
    {
        return $this->state(fn (): array => ['status' => OrderStatus::Confirmed, 'confirmed_at' => now()]);
    }

    public function cancelled(): self
    {
        return $this->state(fn (): array => ['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
    }

    public function delivered(): self
    {
        return $this->state(fn (): array => ['status' => OrderStatus::Delivered, 'confirmed_at' => now()->subDays(3), 'shipped_at' => now()->subDays(2), 'delivered_at' => now()]);
    }

    /** Prepaid (a card at checkout): nothing to collect on delivery. */
    public function prepaid(): self
    {
        return $this->state(fn (): array => ['payment_method' => 'prepaid', 'cod_amount' => 0]);
    }
}
