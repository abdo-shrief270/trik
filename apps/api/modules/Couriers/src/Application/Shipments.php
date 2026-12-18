<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use Modules\Addresses\Application\Places;
use Modules\Addresses\Domain\Currency;
use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Governorate;
use Modules\Couriers\Application\Contracts\CourierAccount;
use Modules\Couriers\Application\Contracts\CourierCapability;
use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Application\Contracts\CourierRequestFailed;
use Modules\Couriers\Application\Contracts\ShipmentRequest;
use Modules\Couriers\Application\Contracts\TrackingUpdate;
use Modules\Couriers\Application\Contracts\UnsupportedByCourier;
use Modules\Couriers\Application\Jobs\StartRescue;
use Modules\Couriers\Infrastructure\Labels\LabelPdf;
use Modules\Couriers\Infrastructure\Models\Account;
use Modules\Couriers\Infrastructure\Models\Shipment;
use Modules\Couriers\Infrastructure\Models\ShipmentEvent;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Application\OrderTimeline;
use Modules\Orders\Domain\DeliveryStatus;
use Modules\Orders\Domain\OrderStatus;

/**
 * Shipments booked with a courier (#113, #195, #202) and their tracking. A tracking update is kept once (the provider's
 * event id), moves the shipment's status forward, and hands the delivery status to Orders (ManageOrder::recordDelivery),
 * which moves the order and announces it (OrderDeliveryChanged → the customer's update). A failed attempt starts a
 * delivery rescue (#196). A return pickup's tracking moves its return (#197), never the order. All methods run inside
 * the workspace.
 */
final class Shipments
{
    /** Seconds after a failed attempt from which another failed report is a new attempt (not the same one again). */
    private const int NEW_ATTEMPT_AFTER = 6 * 3600;

    public function __construct(
        private readonly CourierAccounts $accounts,
        private readonly CourierProviders $providers,
        private readonly OrderReader $orders,
        private readonly ManageOrder $manage,
        private readonly TenantContext $tenant,
        private readonly Suggestions $suggestions,
    ) {}

    /**
     * Books the order's delivery with a courier: the account asked for, the courier asked for, or (neither) the
     * suggested courier, else the default account. One per order: an existing one is returned as it is. The choice is
     * the seller's decision on the suggestion (#204): a different courier is logged as an override.
     *
     * @return array{0: Shipment, 1: bool} the shipment, and whether it was booked now
     */
    public function book(string $orderId, ?string $accountId, ?string $providerKey, ?string $actorId, ?string $overrideReason = null): array
    {
        // the order first: another workspace's order is a 404 whatever the courier (never a hint that it exists)
        $this->orders->find($orderId) ?? throw Problem::notFound();
        if ($accountId === null && $providerKey === null) {
            $accountId = $this->suggestions->forOrder($orderId)->suggested_account_id;
        }
        [$provider, $account, $model] = $this->accounts->resolve($accountId, $providerKey);

        return DB::transaction(function () use ($orderId, $provider, $account, $model, $actorId, $overrideReason): array {
            $order = $this->orders->find($orderId) ?? throw Problem::notFound();
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['couriers-shipment:'.$orderId]);
            $existing = Shipment::query()->where('order_id', $orderId)->where('kind', 'delivery')->first();
            if ($existing !== null) {
                return [$existing, false];
            }
            if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::ReadyToShip], true)) {
                throw Problem::conflict('order-not-ready', 'Only a confirmed order can be shipped.');
            }

            try {
                $booked = $provider->book($this->request($order, $order->isCod() ? $order->codAmount : 0), $account);
            } catch (CourierRequestFailed $e) {
                $model?->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 255)])->save();
                throw Problem::make(502, 'courier-unavailable', 'The courier did not accept the shipment: '.$e->getMessage());
            }

            $shipment = Shipment::query()->create([
                'order_id' => $orderId,
                'account_id' => $model?->id,
                'kind' => 'delivery',
                'provider' => $provider->key(),
                'tracking_number' => $booked->trackingNumber,
                'tracking_url' => $booked->trackingUrl,
                'waybill' => $booked->waybill,
                'governorate' => $order->address['governorate'] ?? null,
                'area' => self::area($order),
                'cod_amount' => $order->isCod() ? $order->codAmount : 0,
                'next_poll_at' => in_array(CourierCapability::Polling, $provider->capabilities(), true) ? now()->addMinutes(self::pollMinutes()) : null,
                'created_by' => $actorId,
            ]);
            if ($booked->label !== null) {
                $this->keepLabel($shipment, $booked->label);
            }
            $this->manage->setTracking($orderId, $provider->name(), $booked->trackingNumber, $booked->trackingUrl, $actorId);
            $this->suggestions->decide($orderId, $model?->id, $provider->key(), $actorId, $overrideReason);

            return [$shipment, true];
        });
    }

    /**
     * Books a pickup from the customer for a return or an exchange (#197): a shipment of kind `return` whose tracking
     * moves the return, never the order.
     */
    public function bookReturnPickup(string $orderId, ?string $accountId, ?string $actorId): Shipment
    {
        $order = $this->orders->find($orderId) ?? throw Problem::notFound();
        $delivery = Shipment::query()->where('order_id', $orderId)->where('kind', 'delivery')->first();
        [$provider, $account, $model] = $this->accounts->resolve($accountId ?? $delivery?->account_id, $accountId === null && $delivery !== null && $delivery->account_id === null ? $delivery->provider : null);
        if (! in_array(CourierCapability::ReturnPickup, $provider->capabilities(), true)) {
            throw Problem::conflict('courier-unsupported', 'This courier can\'t pick up returns through Trik. Book the pickup with the courier and record it.');
        }
        try {
            $booked = $provider->bookReturn($this->request($order, 0, 'Return of order '.$order->number), $account);
        } catch (CourierRequestFailed $e) {
            throw Problem::make(502, 'courier-unavailable', 'The courier did not accept the pickup: '.$e->getMessage());
        }

        return Shipment::query()->create([
            'order_id' => $orderId,
            'account_id' => $model?->id,
            'kind' => 'return',
            'provider' => $provider->key(),
            'tracking_number' => $booked->trackingNumber,
            'tracking_url' => $booked->trackingUrl,
            'waybill' => $booked->waybill,
            'governorate' => $order->address['governorate'] ?? null,
            'area' => self::area($order),
            'cod_amount' => 0,
            'next_poll_at' => in_array(CourierCapability::Polling, $provider->capabilities(), true) ? now()->addMinutes(self::pollMinutes()) : null,
            'created_by' => $actorId,
        ]);
    }

    /** A courier's tracking event (queued from its webhook, or read by polling): kept once; the order follows. */
    public function track(string $provider, TrackingUpdate $update): void
    {
        $rescue = null;
        DB::transaction(function () use ($provider, $update, &$rescue): void {
            /** @var Shipment|null $shipment */
            $shipment = Shipment::query()->where('provider', $provider)->where('tracking_number', $update->trackingNumber)->lockForUpdate()->first();
            if ($shipment === null) {
                return;
            }
            $kept = DB::table('couriers_shipment_events')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'workspace_id' => $this->tenant->require(),
                'shipment_id' => $shipment->id,
                'provider_event_id' => $update->eventId,
                'status' => $update->status?->value,
                'raw_status' => $update->rawStatus,
                'occurred_at' => $update->occurredAt,
                'created_at' => now(),
            ]);
            if ($kept === 0) {
                return; // a redelivery
            }
            $shipment->last_event_at = now();
            if ($update->status === null) {
                $shipment->save();

                return; // a status that changes nothing
            }
            // a failed attempt counts (and asks the customer) once: the same attempt reported again under another event
            // id (a webhook and a poll, or a courier's redelivery) neither counts twice nor sends a second rescue. A new
            // attempt follows another status (out for delivery again), or comes hours after the last failed one.
            $newAttempt = $update->status === DeliveryStatus::FailedAttempt && ($update->status->follows($shipment->status)
                || ($shipment->status === DeliveryStatus::FailedAttempt && $shipment->status_at !== null
                    && $update->occurredAt->getTimestamp() - $shipment->status_at->getTimestamp() >= self::NEW_ATTEMPT_AFTER));
            if ($newAttempt) {
                $shipment->attempts++;
                $shipment->status_at = Carbon::instance($update->occurredAt);
            }
            if ($update->status === DeliveryStatus::Delivered && $shipment->delivered_at === null) {
                $shipment->delivered_at = Carbon::instance($update->occurredAt);
            }
            if ($update->status === DeliveryStatus::Returned && $shipment->returned_at === null) {
                $shipment->returned_at = Carbon::instance($update->occurredAt);
            }
            if ($update->status->follows($shipment->status)) {
                $shipment->fill(['status' => $update->status, 'status_at' => $update->occurredAt]);
            }
            if ($shipment->isFinal()) {
                $shipment->next_poll_at = null;
            }
            $shipment->save();

            if ($shipment->kind === 'return') {
                app(Returns::class)->pickupTracked($shipment, $update->status);

                return;
            }
            $this->manage->recordDelivery($shipment->order_id, $update->status, 'courier:'.$provider);
            if ($update->status === DeliveryStatus::FailedAttempt) {
                $rescue = $newAttempt ? [$shipment->id, $shipment->attempts] : null;
            } else {
                app(Rescues::class)->closeOpen($shipment->id, $update->status);
            }
        });
        if ($rescue !== null) {
            StartRescue::dispatch($rescue[0], $rescue[1])->afterCommit();
        }
    }

    /**
     * The polling fallback (#202): reads the shipment's tracking from the courier when its webhooks are late, and applies
     * what is new. Next poll in `poll_minutes`, none once the shipment is delivered or returned.
     */
    public function poll(string $shipmentId): void
    {
        $shipment = Shipment::query()->find($shipmentId);
        if ($shipment === null || $shipment->isFinal() || $shipment->next_poll_at === null) {
            return;
        }
        $shipment->forceFill(['next_poll_at' => now()->addMinutes(self::pollMinutes())])->save();
        try {
            [$provider, $account] = $this->connector($shipment);
            $updates = $provider->track($account, $shipment->tracking_number);
        } catch (UnsupportedByCourier|UnreadableSecret|Problem) {
            $shipment->forceFill(['next_poll_at' => null])->save(); // nothing to poll with: webhooks only

            return;
        } catch (CourierRequestFailed $e) {
            Log::warning('courier poll failed', ['shipment' => $shipment->id, 'provider' => $shipment->provider, 'error' => $e->getMessage()]);

            return;
        }
        foreach ($updates as $update) {
            if ($update->trackingNumber === $shipment->tracking_number) {
                $this->track($shipment->provider, $update);
            }
        }
    }

    /**
     * Asks the courier for another attempt on a day (a person after a call, or the customer's rescue answer, #196).
     * 409 `courier-unsupported`, `not-shipped`; 502 `courier-unavailable`.
     */
    public function reschedule(string $orderId, DateTimeImmutable $day, ?string $actorId, string $channel = 'agent'): Shipment
    {
        $shipment = $this->openDelivery($orderId);
        [$provider, $account] = $this->connector($shipment);
        $this->call(fn () => $provider->reschedule($account, $shipment->tracking_number, $day), $provider, CourierCapability::Reschedule);
        OrderTimeline::add($orderId, 'delivery_rescheduled', $actorId, ['date' => $day->format('Y-m-d'), 'channel' => $channel, 'courier' => $provider->key()]);

        return $shipment;
    }

    /** Sends the order's current address to the courier for the shipment on its way (#196). */
    public function pushAddress(string $orderId, ?string $actorId, string $channel = 'agent'): Shipment
    {
        $shipment = $this->openDelivery($orderId);
        $order = $this->orders->find($orderId) ?? throw Problem::notFound();
        [$provider, $account] = $this->connector($shipment);
        $this->call(fn () => $provider->updateAddress($account, $shipment->tracking_number, $order->address), $provider, CourierCapability::AddressUpdate);
        $shipment->forceFill(['governorate' => $order->address['governorate'] ?? null, 'area' => self::area($order)])->save();
        OrderTimeline::add($orderId, 'delivery_address_sent', $actorId, ['channel' => $channel, 'courier' => $provider->key()]);

        return $shipment;
    }

    /**
     * The order's delivery and its tracking history, newest first.
     *
     * @return array{0: Shipment|null, 1: list<ShipmentEvent>}
     */
    public function forOrder(string $orderId): array
    {
        $shipment = Shipment::query()->where('order_id', $orderId)->where('kind', 'delivery')->first();
        $events = $shipment === null ? [] : array_values(ShipmentEvent::query()->where('shipment_id', $shipment->id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get()->all());

        return [$shipment, $events];
    }

    /**
     * The labels of these orders' deliveries as one PDF: the courier's own when every shipment is on one account whose
     * courier prints labels, otherwise Trik's. 422 `not-shipped` lists orders without a shipment.
     *
     * @param  list<string>  $orderIds
     */
    public function labels(array $orderIds): string
    {
        $shipments = Shipment::query()->whereIn('order_id', $orderIds)->where('kind', 'delivery')->get()->keyBy('order_id');
        $missing = array_values(array_diff($orderIds, $shipments->keys()->all()));
        if ($missing !== []) {
            throw Problem::unprocessable('not-shipped', 'Some orders have no shipment yet.', ['order_ids' => $missing]);
        }
        /** @var list<Shipment> $list */
        $list = array_values(array_map(fn (string $id): Shipment => $shipments[$id], $orderIds));
        if (count($list) === 1 && $list[0]->label_path !== null && Storage::disk(self::disk())->exists($list[0]->label_path)) {
            return (string) Storage::disk(self::disk())->get($list[0]->label_path);
        }
        $accounts = array_unique(array_map(fn (Shipment $s): string => $s->account_id ?? '-', $list));
        if (count($accounts) === 1 && $list[0]->account_id !== null) {
            try {
                [$provider, $account] = $this->connector($list[0]);
                $capability = count($list) === 1 ? CourierCapability::Labels : CourierCapability::BulkLabels;
                if (in_array($capability, $provider->capabilities(), true)) {
                    $pdf = count($list) === 1 ? $provider->label($account, $list[0]->tracking_number)
                        : $provider->labels($account, array_map(fn (Shipment $s): string => $s->tracking_number, $list));
                    if ($pdf !== null) {
                        if (count($list) === 1) {
                            $this->keepLabel($list[0], $pdf);
                        }

                        return $pdf;
                    }
                }
            } catch (CourierRequestFailed|UnsupportedByCourier|UnreadableSecret|Problem $e) {
                Log::info('courier label unavailable, printing Trik\'s', ['provider' => $list[0]->provider, 'error' => $e->getMessage()]);
            }
        }
        $orders = $this->orders->many($orderIds);

        return LabelPdf::render(array_map(fn (Shipment $s): array => $this->labelFields($s, $orders[$s->order_id] ?? null), $list));
    }

    /**
     * What a label shows, for Trik's PDF and its printable HTML.
     *
     * @return array{courier: string, tracking_number: string, order_number: string, cod: string, pieces: int, phone: string, governorate: string|null, area: string|null, street: string|null, date: string, address_line: string|null, name: string|null}
     */
    public function labelFields(Shipment $shipment, ?OrderSnapshot $order): array
    {
        $digits = Currency::minorDigits($order === null ? 'EGP' : $order->currency);
        $pieces = $order === null ? 1 : max(1, array_sum(array_column($this->orders->items($order->id), 'quantity')));

        return [
            'courier' => $this->providers->get($shipment->provider)?->name() ?? ucfirst($shipment->provider),
            'tracking_number' => $shipment->tracking_number,
            'order_number' => $order === null ? '' : $order->number,
            'cod' => sprintf('%s %s', $order === null ? 'EGP' : $order->currency, number_format(((int) $shipment->cod_amount) / 10 ** $digits, $digits)),
            'pieces' => $pieces,
            'phone' => $order === null ? '' : $order->customerPhone,
            'governorate' => Places::nameOf($shipment->governorate, 'en'), // a governorate or a Gulf region (#296)
            'area' => $shipment->area,
            'street' => $order === null ? null : ($order->address['street'] ?? null),
            'date' => ($shipment->created_at ?? now())->format('Y-m-d'),
            'address_line' => $order === null ? null : self::addressLine($order),
            'name' => $order?->customerName,
        ];
    }

    /**
     * The connector and the account of a shipment (UnreadableSecret propagates).
     *
     * @return array{0: CourierProvider, 1: CourierAccount|null}
     */
    public function connector(Shipment $shipment): array
    {
        $provider = $this->providers->forWorkspace($shipment->workspace_id, $shipment->provider)
            ?? throw Problem::conflict('courier-unavailable', 'This courier is not available any more.');
        if ($shipment->account_id === null) {
            return [$provider, null];
        }
        $account = Account::query()->whereKey($shipment->account_id)->where('status', 'active')->first()
            ?? throw Problem::conflict('account-disconnected', 'The courier account of this shipment is disconnected.');

        return [$provider, $account->toAccount()];
    }

    private function openDelivery(string $orderId): Shipment
    {
        $this->orders->find($orderId) ?? throw Problem::notFound();
        $shipment = Shipment::query()->where('order_id', $orderId)->where('kind', 'delivery')->first();
        if ($shipment === null || $shipment->isFinal()) {
            throw Problem::conflict('not-shipped', 'This order has no shipment on its way.');
        }

        return $shipment;
    }

    private function call(\Closure $call, CourierProvider $provider, CourierCapability $capability): void
    {
        if (! in_array($capability, $provider->capabilities(), true)) {
            throw Problem::conflict('courier-unsupported', "This courier can't take that through Trik ({$capability->value}).");
        }
        try {
            $call();
        } catch (UnsupportedByCourier) {
            throw Problem::conflict('courier-unsupported', "This courier can't take that through Trik ({$capability->value}).");
        } catch (CourierRequestFailed $e) {
            throw Problem::make(502, 'courier-unavailable', 'The courier did not accept it: '.$e->getMessage());
        } catch (UnreadableSecret) {
            throw Problem::conflict('secret-unreadable', 'This courier account\'s credentials can\'t be read any more. Enter them again.');
        }
    }

    private function request(OrderSnapshot $order, int $cod, ?string $description = null): ShipmentRequest
    {
        $items = $this->orders->items($order->id);

        return new ShipmentRequest(
            $order->number, $order->customerName ?? '', $order->customerPhone, $order->address, $cod, $order->currency,
            max(1, array_sum(array_column($items, 'quantity'))),
            $description ?? mb_substr(implode(', ', array_map(fn (array $i): string => $i['quantity'].' × '.$i['title'], $items)), 0, 200),
        );
    }

    private function keepLabel(Shipment $shipment, string $pdf): void
    {
        $path = "couriers/labels/{$shipment->workspace_id}/{$shipment->id}.pdf";
        Storage::disk(self::disk())->put($path, $pdf);
        $shipment->forceFill(['label_path' => $path])->save();
    }

    private static function area(OrderSnapshot $order): ?string
    {
        $area = $order->address['area'] ?? null;

        return is_string($area) && $area !== '' ? mb_substr(trim($area), 0, 120) : null;
    }

    private static function addressLine(OrderSnapshot $order): ?string
    {
        $a = $order->address;
        $region = is_string($a['governorate'] ?? null) ? Places::nameOf($a['governorate']) : null;
        $parts = array_filter([$a['building'] ?? null, $a['street'] ?? null, $a['area'] ?? null, $region,
            isset($a['floor']) ? 'دور '.$a['floor'] : null, isset($a['apartment']) ? 'شقة '.$a['apartment'] : null, $a['landmark'] ?? null],
            fn (?string $v): bool => $v !== null && $v !== '');

        return $parts === [] ? ($a['raw'] ?? null) : implode('، ', $parts);
    }

    private static function disk(): string
    {
        return (string) config('trik.couriers.disk', 'local');
    }

    private static function pollMinutes(): int
    {
        return max(15, (int) config('trik.couriers.poll_minutes', 120));
    }
}
