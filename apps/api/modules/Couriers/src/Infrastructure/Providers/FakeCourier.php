<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Providers;

use DateTimeImmutable;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Couriers\Application\Contracts\BookedShipment;
use Modules\Couriers\Application\Contracts\CourierAccount;
use Modules\Couriers\Application\Contracts\CourierCapability;
use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Application\Contracts\CourierRequestFailed;
use Modules\Couriers\Application\Contracts\InvalidWebhook;
use Modules\Couriers\Application\Contracts\SettlementLine;
use Modules\Couriers\Application\Contracts\SettlementReport;
use Modules\Couriers\Application\Contracts\ShipmentRequest;
use Modules\Couriers\Application\Contracts\TrackingUpdate;
use Modules\Orders\Domain\DeliveryStatus;

/**
 * A courier that exists only in Trik (#113, #202): for tests, local development and the System Lab. It does everything a
 * real connector can (every capability but its own labels, so Trik's label is exercised), moves no parcel, and calls
 * nothing outside Trik. Turned off in production (COURIERS_FAKE_ENABLED).
 *
 * - Credentials: `api_key` (8–128 characters). `invalid-key` fails the account check; a key starting with `fail` makes
 *   every call fail like a courier that is down.
 * - Bookings: tracking numbers `FAKE…` (returns `FAKR…`), `https://courier.example/track/<n>`; a booking with an
 *   idempotency key always gets the same number (bookings() counts the calls).
 * - Webhooks, signed with the account's webhook secret (its own URL) or COURIERS_FAKE_SECRET (`/webhooks/couriers/fake`):
 *
 *       X-Fake-Courier-Signature: sha256=<hex HMAC-SHA256 of the raw body>
 *       {"events": [{"id": "evt-1", "tracking_number": "FAKE…", "status": "OUT_FOR_DELIVERY", "at": "2026-12-17T10:00:00Z"}]}
 *
 * - Polling, reschedules, address changes and settlements read and write a small script in the cache (script(),
 *   scriptSettlement(), calls()), so tests and the lab can play a courier's side.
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
        'REFUSED' => DeliveryStatus::Returned,
        'RETURNED_TO_SENDER' => DeliveryStatus::Returned,
    ];

    private const TTL = 86400;

    public function key(): string
    {
        return 'fake';
    }

    public function name(): string
    {
        return 'Fake courier';
    }

    public function capabilities(): array
    {
        return [CourierCapability::Polling, CourierCapability::Reschedule, CourierCapability::AddressUpdate,
            CourierCapability::ReturnPickup, CourierCapability::Settlements];
    }

    public function credentialRules(): array
    {
        return ['api_key' => ['required', 'string', 'min:8', 'max:128']];
    }

    public function verifyAccount(CourierAccount $account): void
    {
        $this->guard($account);
        if ($account->credential('api_key') === 'invalid-key') {
            throw new CourierRequestFailed('The courier refused the API key.');
        }
    }

    public function book(ShipmentRequest $request, ?CourierAccount $account = null): BookedShipment
    {
        $this->guard($account);
        // like a courier that honours an idempotency key: the same key books the same parcel again
        $number = 'FAKE'.($request->idempotencyKey === null ? Str::upper(Str::random(12)) : self::numberFor($request->idempotencyKey));
        Cache::add('couriers:fake:bookings:'.$number, 0, self::TTL);
        Cache::increment('couriers:fake:bookings:'.$number);

        return new BookedShipment($number, 'https://courier.example/track/'.$number);
    }

    /** How many times the fake courier was asked to book this tracking number (a retry with the same key asks again). */
    public static function bookings(string $trackingNumber): int
    {
        return (int) Cache::get('couriers:fake:bookings:'.$trackingNumber, 0);
    }

    /** The tracking number (after `FAKE`) the fake courier gives a booking with this idempotency key. */
    public static function numberFor(string $idempotencyKey): string
    {
        return Str::upper(substr(hash('sha256', 'fake-courier:'.$idempotencyKey), 0, 12));
    }

    public function label(?CourierAccount $account, string $trackingNumber): ?string
    {
        return null;
    }

    public function labels(?CourierAccount $account, array $trackingNumbers): ?string
    {
        return null;
    }

    public function track(?CourierAccount $account, string $trackingNumber): array
    {
        $this->guard($account);
        $events = Cache::get(self::scriptKey($trackingNumber), []);

        return $this->parseWebhook(['events' => is_array($events) ? array_values($events) : []]);
    }

    public function reschedule(?CourierAccount $account, string $trackingNumber, DateTimeImmutable $day): void
    {
        $this->guard($account);
        self::record($trackingNumber, ['reschedule', $day->format('Y-m-d')]);
    }

    public function updateAddress(?CourierAccount $account, string $trackingNumber, array $address): void
    {
        $this->guard($account);
        self::record($trackingNumber, ['address', (string) json_encode($address, JSON_UNESCAPED_UNICODE)]);
    }

    public function bookReturn(ShipmentRequest $request, ?CourierAccount $account = null): BookedShipment
    {
        $this->guard($account);
        $number = 'FAKR'.Str::upper(Str::random(12));

        return new BookedShipment($number, 'https://courier.example/track/'.$number);
    }

    public function settlements(?CourierAccount $account, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $this->guard($account);
        $reports = Cache::get(self::settlementKey($account === null ? 'none' : $account->id), []);
        $out = [];
        foreach (is_array($reports) ? $reports : [] as $r) {
            $day = new DateTimeImmutable((string) $r['settled_on']);
            if ($day < $from || $day > $to) {
                continue;
            }
            $out[] = new SettlementReport((string) $r['reference'], $day, (string) ($r['currency'] ?? 'EGP'), array_map(
                fn (array $l): SettlementLine => new SettlementLine((string) $l['tracking_number'], (int) $l['cod'], (int) $l['fees'], $day),
                array_values((array) $r['lines']),
            ));
        }

        return $out;
    }

    public function verifyWebhook(string $body, array $headers, ?string $secret = null): void
    {
        $secret ??= (string) config('trik.couriers.fake.secret', '');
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

    /**
     * What the fake courier answers when Trik polls this shipment (tests and the lab).
     *
     * @param  list<array{id: string, tracking_number: string, status: string, at?: string}>  $events
     */
    public static function script(string $trackingNumber, array $events): void
    {
        Cache::put(self::scriptKey($trackingNumber), $events, self::TTL);
    }

    /**
     * A settlement the fake courier reports for an account (tests and the lab).
     *
     * @param  list<array{tracking_number: string, cod: int, fees: int}>  $lines
     */
    public static function scriptSettlement(string $accountId, string $reference, string $settledOn, array $lines, string $currency = 'EGP'): void
    {
        $reports = Cache::get(self::settlementKey($accountId), []);
        $reports = is_array($reports) ? $reports : [];
        $reports[] = ['reference' => $reference, 'settled_on' => $settledOn, 'currency' => $currency, 'lines' => $lines];
        Cache::put(self::settlementKey($accountId), $reports, self::TTL);
    }

    /**
     * The reschedules and address changes the fake courier was asked for, oldest first.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function calls(string $trackingNumber): array
    {
        $calls = Cache::get('couriers:fake:calls:'.$trackingNumber, []);

        return is_array($calls) ? array_values($calls) : [];
    }

    /** @param array{0: string, 1: string} $call */
    private static function record(string $trackingNumber, array $call): void
    {
        Cache::put('couriers:fake:calls:'.$trackingNumber, [...self::calls($trackingNumber), $call], self::TTL);
    }

    private static function scriptKey(string $trackingNumber): string
    {
        return 'couriers:fake:track:'.$trackingNumber;
    }

    private static function settlementKey(string $accountId): string
    {
        return 'couriers:fake:settlements:'.$accountId;
    }

    /** A key starting with "fail": the courier is down. */
    private function guard(?CourierAccount $account): void
    {
        if ($account !== null && str_starts_with($account->credential('api_key'), 'fail')) {
            throw new CourierRequestFailed('The courier did not answer.', unreachable: true);
        }
    }
}
