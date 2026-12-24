<?php

declare(strict_types=1);

namespace Modules\StorePages\Application;

use App\Support\Cache\BriefAnswer;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Commerce\Application\StorePages\ConnectedStore;
use Modules\Commerce\Application\StorePages\ConnectedStores;
use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Confirmation\Application\SettingsWriter;
use Modules\Orders\Application\StoreOrders;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Trik's page inside the store: the shop's day in numbers, the orders that need a call, whether everything is connected and
 * what is left to set up. Only this store's orders and carts; kept a few seconds, so a team opening it asks the database once.
 */
final class StoreSummary
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspaceLocale $locale,
        private readonly StoreOrders $orders,
        private readonly SettingsWriter $confirmation,
        private readonly ConfirmationEngine $engine,
        private readonly NumberDirectory $numbers,
        private readonly ConnectedStores $stores,
        private readonly PageSettings $settings,
    ) {}

    /** @return array<string, mixed> */
    public function of(ConnectedStore $store): array
    {
        /** @var array<string, mixed> $kept */
        $kept = BriefAnswer::remember('store-pages:summary:'.$this->tenant->require().':'.$store->id, (int) config('store_pages.summary_cache_seconds', 10), fn (): array => $this->numbers($store));

        // the switches and the connection are read every time: a change made a second ago shows
        return [...$kept, ...$this->state($store)];
    }

    /** @return array<string, mixed> */
    private function numbers(ConnectedStore $store): array
    {
        ['timezone' => $timezone, 'currency' => $currency] = $this->locale->get($this->tenant->require());
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $numbers = $this->orders->numbers($today->utc(), $today->addDay()->startOfDay()->utc(), $currency, $store->orders);
        $cancelled = Words::money($numbers['cancelled_minor'], $currency);
        unset($numbers['cancelled_minor']);

        return [
            'date' => $today->toDateString(),
            'timezone' => $timezone,
            'currency' => $currency,
            'numbers' => [...$numbers, 'cancelled_amount' => $cancelled],
            'needs_call' => array_map(fn (array $o): array => [
                'order_id' => $o['order_id'], 'external_id' => ConnectedStores::storeOrderId($o['external_id']), 'number' => $o['number'], 'customer_name' => $o['customer_name'],
                'total' => Words::money($o['total'], $o['currency']), 'reason' => Words::reason($o['reason']),
            ], $this->orders->needsCall($store->orders)),
            // this week: today and the six days before it
            'carts' => $this->stores->carts($store->id, $today->subDays(6)->utc()),
            'last_order_at' => $this->orders->lastPlacedAt($store->orders),
        ];
    }

    /** @return array<string, mixed> */
    private function state(ConnectedStore $store): array
    {
        $settings = $this->confirmation->current();
        $number = $this->numbers->standing(is_string($settings['number_id']) ? $settings['number_id'] : null);
        $connected = $number !== null && $number['connected'];

        return [
            'connection' => [
                'store' => ['status' => 'connected', 'last_event_at' => $store->lastEventAt?->format(DATE_ATOM), 'last_error' => $store->lastError],
                'whatsapp' => [
                    'status' => $connected ? 'connected' : ($number === null ? 'none' : 'disconnected'),
                    'number' => $number['phone'] ?? null,
                    'quality' => $connected ? $number['quality'] : null,
                    'disconnected_at' => $number['disconnected_at'] ?? null,
                ],
                'automatic_confirmation' => $settings['enabled'] === true && $settings['template_name'] !== null,
                // orders whose message goes out by itself once a number is back
                'waiting_orders' => $connected ? 0 : $this->orders->countOf($this->engine->waitingForNumber(), $store->orders),
                'needs_call_after' => PageSettings::needsCallAfter($settings),
            ],
            'setup' => [
                'store' => true,
                'whatsapp' => $connected,
                'message' => $settings['enabled'] === true && $settings['template_name'] !== null,
                'test' => $store->testedAt !== null || ($number['verified'] ?? false),
            ],
            'settings_revision' => $this->settings->revision($store, $settings),
            'app_url' => AppLinks::to(),
            'links' => AppLinks::all(),
        ];
    }
}
