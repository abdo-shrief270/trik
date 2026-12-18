<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

use DateTimeImmutable;

/**
 * What every courier connector implements (#113, #202). A provider books shipments on the seller's own account, reads
 * its tracking (webhooks, and on demand where it can: the polling fallback), normalising its statuses to Orders'
 * DeliveryStatus (picked_up, in_transit, out_for_delivery, failed_attempt, delivered, returned). Statuses it can't map
 * come back with a null status: kept on the shipment's history, they change nothing.
 *
 * Providers are stateless (Octane): the account (decrypted credentials, webhook secret) comes in with each call. A null
 * account is only allowed for the fake courier (tests and the System Lab without a connected account). Anything beyond
 * booking and webhooks is a capability (CourierCapability); a call outside them throws UnsupportedByCourier. Failures
 * of the courier itself (refused, unreachable, bad credentials) throw CourierRequestFailed with a message that carries
 * no personal data.
 */
interface CourierProvider
{
    /** The provider's key in URLs and tables, e.g. "fake", "bosta". */
    public function key(): string;

    /** The courier's name as the order shows it. */
    public function name(): string;

    /** @return list<CourierCapability> */
    public function capabilities(): array;

    /**
     * Validation rules for the account's credentials (keys the seller types in when connecting).
     *
     * @return array<string, list<string>>
     */
    public function credentialRules(): array;

    /** Checks the credentials with the courier (a harmless read). Throws CourierRequestFailed when they don't work. */
    public function verifyAccount(CourierAccount $account): void;

    /** Books a shipment. Throws CourierRequestFailed when the courier refuses or doesn't answer. */
    public function book(ShipmentRequest $request, ?CourierAccount $account = null): BookedShipment;

    /** The shipment's label as PDF bytes (Labels), or null when the courier has none: Trik prints its own. */
    public function label(?CourierAccount $account, string $trackingNumber): ?string;

    /**
     * One PDF with the labels of many shipments (BulkLabels).
     *
     * @param  list<string>  $trackingNumbers
     */
    public function labels(?CourierAccount $account, array $trackingNumbers): ?string;

    /**
     * The shipment's tracking events as the courier has them now (Polling), normalised like the webhook's.
     *
     * @return list<TrackingUpdate>
     */
    public function track(?CourierAccount $account, string $trackingNumber): array;

    /** Asks for another delivery attempt on a day (Reschedule). */
    public function reschedule(?CourierAccount $account, string $trackingNumber, DateTimeImmutable $day): void;

    /**
     * Changes where a shipment on its way goes (AddressUpdate).
     *
     * @param  array<string, string|null>  $address  the structured address (Address::toArray)
     */
    public function updateAddress(?CourierAccount $account, string $trackingNumber, array $address): void;

    /** Books a pickup from the customer, for a return or an exchange (ReturnPickup). */
    public function bookReturn(ShipmentRequest $request, ?CourierAccount $account = null): BookedShipment;

    /**
     * The settlements made between two days (Settlements).
     *
     * @return list<SettlementReport>
     */
    public function settlements(?CourierAccount $account, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * Checks a tracking webhook's signature, on the raw body. Throws InvalidWebhook when it doesn't hold. `$secret` is the
     * account's webhook secret when the webhook came to the account's own URL.
     *
     * @param  array<string, list<string|null>|string|null>  $headers
     */
    public function verifyWebhook(string $body, array $headers, ?string $secret = null): void;

    /**
     * The tracking updates in a webhook payload (already verified), normalised.
     *
     * @param  array<mixed>  $payload
     * @return list<TrackingUpdate>
     *
     * @throws InvalidWebhook when the payload isn't the provider's shape
     */
    public function parseWebhook(array $payload): array;
}
