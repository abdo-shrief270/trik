<?php

declare(strict_types=1);

namespace Modules\Couriers\Application\Contracts;

/**
 * What every courier connector implements (#113; Bosta, Mylerz, Aramex, J&T… are #202). A provider books shipments and
 * reads its own tracking webhooks, normalising its statuses to Orders' DeliveryStatus (picked_up, in_transit,
 * out_for_delivery, failed_attempt, delivered, returned). Statuses it can't map come back with a null status: they are
 * kept on the shipment's history and change nothing.
 *
 * Providers are stateless (Octane): credentials come in with each call once accounts exist (#202).
 */
interface CourierProvider
{
    /** The provider's key in URLs and tables, e.g. "fake", "bosta". */
    public function key(): string;

    /** The courier's name as the order shows it. */
    public function name(): string;

    /** Books a shipment. Throws CourierRequestFailed when the courier refuses or doesn't answer. */
    public function book(ShipmentRequest $request): BookedShipment;

    /**
     * Checks a tracking webhook's signature, on the raw body. Throws InvalidWebhook when it doesn't hold.
     *
     * @param  array<string, list<string|null>|string|null>  $headers
     */
    public function verifyWebhook(string $body, array $headers): void;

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
