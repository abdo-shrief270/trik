<?php

declare(strict_types=1);

namespace Modules\StorePages\Application;

use App\Support\Features\Features;
use App\Support\Orders\ConfirmationLadders;
use App\Support\Risk\RiskThreshold;
use App\Support\Tenancy\TenantContext;
use Modules\Commerce\Application\StorePages\ConnectedStore;
use Modules\Commerce\Application\StorePages\ConnectedStores;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\StoreOrders;
use Modules\Orders\Domain\BoardStage;
use Modules\Orders\Domain\RiskBand;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * "Can I ship this?" for the store's own orders: the column of its orders list and the box on an order. A handful of queries
 * for the whole page. No phone number: the store has it already, and "Call" is its own `tel:` link.
 */
final class OrderBoxes
{
    public const int MAX = 50;

    public function __construct(
        private readonly StoreOrders $orders,
        private readonly ConfirmationLadders $ladders,
        private readonly RiskThreshold $threshold,
        private readonly TenantContext $tenant,
        private readonly WorkspaceLocale $locale,
        private readonly ConnectedStores $stores,
    ) {}

    /**
     * One entry per id asked for, in that order; `found: false` for one Trik doesn't have from this store.
     *
     * @param  list<string>  $externalIds  as the store writes them
     * @return list<array<string, mixed>>
     */
    public function of(ConnectedStore $store, array $externalIds): array
    {
        $keys = $this->stores->orderKeys($store->id, $externalIds);
        $standing = $this->orders->standing(array_values($keys), $store->orders);
        $steps = $this->ladders->forOrders(array_values(array_map(fn (array $s): string => $s['order']->id, $standing)));
        $ws = $this->tenant->require();
        $high = Features::enabled('risk', $ws) ? $this->threshold->high() : null;
        $timezone = $this->locale->timezone($ws);

        $out = [];
        foreach ($externalIds as $id) {
            $s = $standing[$keys[$id]] ?? null;
            if ($s === null) {
                $out[] = ['external_id' => $id, 'found' => false];

                continue;
            }
            $order = $s['order'];
            $state = self::state($order, $s['stage'], $s['move']['by_customer'] ?? false, $steps[$order->id] ?? null);
            $band = $high === null ? null : RiskBand::of($order->riskScore, $high);
            $clear = ! $order->addressNeedsFix && ($s['address_score'] === null || $s['address_score'] >= (int) config('trik.addresses.low_confidence', 60));
            $out[] = [
                'external_id' => $id,
                'found' => true,
                'order_id' => $order->id,
                'number' => $order->number,
                'confirmation' => [
                    ...Words::state($state),
                    'detail' => match (true) {
                        $state === 'confirmed' => Words::confirmedBy($s['move']['channel'] ?? null, $order->customerName, $s['move']['at'] ?? null, $timezone),
                        str_starts_with($state, 'cancelled') => Words::cancelledBy($s['move']['by_customer'] ?? false, $s['move']['channel'] ?? null, $s['move']['at'] ?? null, $timezone),
                        $state === 'waiting' && $s['asked_at'] !== null => Words::asked($s['asked_at'], $timezone),
                        default => null,
                    },
                    'by' => match (true) {
                        $s['move'] === null => null,
                        $s['move']['by_customer'] || $s['move']['channel'] === 'whatsapp' => 'customer',
                        $s['move']['channel'] === 'store' => 'store',
                        default => 'team',
                    },
                    'at' => ($s['move']['at'] ?? null) === null ? null : (new \DateTimeImmutable($s['move']['at']))->format(DATE_ATOM),
                ],
                'reason' => $s['stage'] === BoardStage::NeedsCall->value ? Words::reason($order->needsCallReason) : null,
                'risk' => $band === null ? null : ['band' => $band->value, 'score' => (int) $order->riskScore, 'label' => Words::band($band->value), 'detail' => Words::history($s['history']['accepted'], $s['history']['finished'])],
                'address' => ['state' => $clear ? 'clear' : 'needs_fix', 'score' => $s['address_score'], 'label' => Words::address($clear ? 'clear' : 'needs_fix')],
                'chat_url' => AppLinks::chat($order->id, $s['conversation_id']),
                'can_send_again' => $order->isCod() && $order->status->isPendingConfirmation(),
            ];
        }

        return $out;
    }

    /** @param  array<string, mixed>|null  $step  the board's own ladder step */
    private static function state(OrderSnapshot $order, string $stage, bool $byCustomer, ?array $step): string
    {
        return match (true) {
            $stage === BoardStage::Cancelled->value => $byCustomer ? 'cancelled_by_customer' : 'cancelled',
            ! $order->isCod() => 'paid_online',
            $stage === BoardStage::Confirmed->value => 'confirmed',
            $order->held => 'on_hold',
            $stage === BoardStage::NeedsCall->value => 'needs_call',
            $order->depositStatus === 'requested' => 'waiting_deposit',
            ($step['status'] ?? null) === 'pending' && ($step['reason'] ?? null) === 'no_number' => 'waiting_number',
            ($step['status'] ?? 'none') === 'none' && $stage === BoardStage::New->value => 'not_asked',
            default => 'waiting',
        };
    }
}
