<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Providers;

use DateTimeImmutable;
use Exception;
use Illuminate\Support\Str;
use Modules\Couriers\Application\Contracts\BookedShipment;
use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Application\Contracts\InvalidWebhook;
use Modules\Couriers\Application\Contracts\ShipmentRequest;
use Modules\Couriers\Application\Contracts\TrackingUpdate;
use Modules\Orders\Domain\DeliveryStatus;

/**
 * A courier that exists only in Trik (#113): for tests, local development and the System Lab. It books instantly
 * (tracking numbers `FAKE…`) and reads webhooks shaped like a real courier's:
 *
 *     POST /webhooks/couriers/fake   X-Fake-Courier-Signature: sha256=<hex HMAC-SHA256 of the body, COURIERS_FAKE_SECRET>
 *     {"events": [{"id": "evt-1", "tracking_number": "FAKE…", "status": "OUT_FOR_DELIVERY", "at": "2026-12-17T10:00:00Z"}]}
 *
 * Its own status names are normalised like a real courier's would be. Turned off in production (COURIERS_FAKE_ENABLED).
 */
final class FakeCourier implements CourierProvider
{
    public const SIGNATURE_HEADER = 'x-fake-courier-signature';

    /** The fake courier's statuses → Trik's. Others (e.g. LABEL_CREATED) are kept and change nothing. */
    public const STATUSES = [
        'PICKED_UP' => DeliveryStatus::PickedUp,
        'IN_TRANSIT' => DeliveryStatus::InTransit,
        'AT_HUB' => DeliveryStatus::InTransit,
        'OUT_FOR_DELIVERY' => DeliveryStatus::OutForDelivery,
        'DELIVERY_FAILED' => DeliveryStatus::FailedAttempt,
        'CUSTOMER_UNREACHABLE' => DeliveryStatus::FailedAttempt,
        'DELIVERED' => DeliveryStatus::Delivered,
        'RETURNED_TO_SENDER' => DeliveryStatus::Returned,
    ];

    public function key(): string
    {
        return 'fake';
    }

    public function name(): string
    {
        return 'Fake courier';
    }

    public function book(ShipmentRequest $request): BookedShipment
    {
        $number = 'FAKE'.Str::upper(Str::random(12));

        return new BookedShipment($number, 'https://courier.example/track/'.$number);
    }

    public function verifyWebhook(string $body, array $headers): void
    {
        $secret = (string) config('trik.couriers.fake.secret', '');
        $given = $headers[self::SIGNATURE_HEADER] ?? null;
        $given = is_array($given) ? ($given[0] ?? null) : $given;
        if ($secret === '' || ! is_string($given) || ! hash_equals(self::sign($body, $secret), $given)) {
            throw new InvalidWebhook('The signature does not match.', unauthorized: true);
        }
    }

    public function parseWebhook(array $payload): array
    {
        $events = $payload['events'] ?? null;
        if (! is_array($events) || ! array_is_list($events) || count($events) > 100) {
            throw new InvalidWebhook('Expected "events": a list of up to 100 tracking events.');
        }

        $updates = [];
        foreach ($events as $e) {
            $tracking = is_array($e) ? ($e['tracking_number'] ?? null) : null;
            $status = is_array($e) ? ($e['status'] ?? null) : null;
            $id = is_array($e) ? ($e['id'] ?? null) : null;
            if (! is_string($tracking) || ! is_string($status) || ! is_string($id) || $tracking === '' || $id === ''
                || strlen($tracking) > 64 || strlen($id) > 128 || strlen($status) > 64) {
                throw new InvalidWebhook('Each event needs an id, a tracking_number and a status.');
            }
            try {
                $at = new DateTimeImmutable(is_string($e['at'] ?? null) ? $e['at'] : 'now');
            } catch (Exception) {
                throw new InvalidWebhook('"at" must be a date and time.');
            }
            $updates[] = new TrackingUpdate($tracking, $id, strtoupper($status), self::STATUSES[strtoupper($status)] ?? null, $at);
        }

        return $updates;
    }

    /** The signature header's value for a body (tests and the System Lab use it to send webhooks). */
    public static function sign(string $body, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }
}
