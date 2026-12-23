<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Providers;

use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Addresses\Domain\Governorate;
use Modules\Couriers\Application\Contracts\BookedShipment;
use Modules\Couriers\Application\Contracts\CourierAccount;
use Modules\Couriers\Application\Contracts\CourierCapability;
use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Application\Contracts\CourierRequestFailed;
use Modules\Couriers\Application\Contracts\InvalidWebhook;
use Modules\Couriers\Application\Contracts\ShipmentRequest;
use Modules\Couriers\Application\Contracts\TrackingUpdate;
use Modules\Couriers\Application\Contracts\UnsupportedByCourier;
use Modules\Orders\Domain\DeliveryStatus;

/**
 * Bosta (Egypt), on the seller's own Bosta business account (#202). **UNTESTED AGAINST THE LIVE API:** written from
 * Bosta's public API v2 documentation and exercised only with HTTP fakes; off unless COURIERS_BOSTA_ENABLED=true, which
 * should wait for a pilot seller's sandbox check. System Lab workspaces never reach it (CourierProviders).
 *
 * - Auth: the account's API key in the `Authorization` header. Base URL `trik.couriers.bosta.base_url`.
 * - Booking: `POST /deliveries?apiVersion=1`, type 10 (send), COD in pounds; return pickups type 25.
 * - Labels: `GET /deliveries/mass-awb?trackingNumbers=…` (one base64 PDF for one or many).
 * - Polling: `GET /deliveries/business/{trackingNumber}` (the current state).
 * - Reschedule / address: `PATCH /deliveries/business/{trackingNumber}` (`scheduledDate` / `dropOffAddress`).
 * - Webhooks: Bosta posts each state change to the account's URL with the `Authorization` value the seller set in
 *   Bosta's dashboard: the account's webhook secret, compared in constant time.
 * - Settlements: no API used here; the seller imports Bosta's settlement sheet (CSV).
 */
final class BostaCourier implements CourierProvider
{
    /** Bosta's state codes → Trik's. The others (created, route assigned, cancelled…) are kept and change nothing. */
    public const STATES = [
        21 => DeliveryStatus::PickedUp,
        24 => DeliveryStatus::InTransit,
        30 => DeliveryStatus::InTransit,
        41 => DeliveryStatus::OutForDelivery,
        45 => DeliveryStatus::Delivered,
        46 => DeliveryStatus::Returned,
        47 => DeliveryStatus::FailedAttempt,
        60 => DeliveryStatus::Returned,
    ];

    private const TYPE_SEND = 10;

    private const TYPE_CUSTOMER_RETURN_PICKUP = 25;

    public function key(): string
    {
        return 'bosta';
    }

    public function name(): string
    {
        return 'Bosta';
    }

    public function capabilities(): array
    {
        return [CourierCapability::Labels, CourierCapability::BulkLabels, CourierCapability::Polling, CourierCapability::Reschedule,
            CourierCapability::AddressUpdate, CourierCapability::ReturnPickup];
    }

    public function credentialRules(): array
    {
        return [
            'api_key' => ['required', 'string', 'min:16', 'max:256'],
            'business_location_id' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }

    public function verifyAccount(CourierAccount $account): void
    {
        $this->read(fn (): Response => $this->client($account)->get('/cities'));
    }

    public function book(ShipmentRequest $request, ?CourierAccount $account = null): BookedShipment
    {
        return $this->create($request, $this->need($account), self::TYPE_SEND);
    }

    public function bookReturn(ShipmentRequest $request, ?CourierAccount $account = null): BookedShipment
    {
        return $this->create($request, $this->need($account), self::TYPE_CUSTOMER_RETURN_PICKUP);
    }

    public function label(?CourierAccount $account, string $trackingNumber): ?string
    {
        return $this->labels($account, [$trackingNumber]);
    }

    public function labels(?CourierAccount $account, array $trackingNumbers): ?string
    {
        $data = $this->read(fn (): Response => $this->client($this->need($account))->get('/deliveries/mass-awb', ['trackingNumbers' => implode(',', $trackingNumbers)]));
        if (! is_string($data['data'] ?? null) || $data['data'] === '') {
            return null; // no label: Trik prints its own
        }
        $pdf = base64_decode($data['data'], true);

        // the bytes as they are: Shipments refuses anything that is not a PDF (502 `label-invalid`)
        return is_string($pdf) ? $pdf : '';
    }

    public function track(?CourierAccount $account, string $trackingNumber): array
    {
        $data = $this->read(fn (): Response => $this->client($this->need($account))->get('/deliveries/business/'.rawurlencode($trackingNumber)));
        $delivery = is_array($data['data'] ?? null) ? $data['data'] : [];
        $state = $delivery['state'] ?? null;
        $code = is_array($state) ? ($state['code'] ?? null) : $state;
        if (! is_int($code)) {
            return [];
        }
        $at = is_string($delivery['updatedAt'] ?? null) ? new DateTimeImmutable($delivery['updatedAt']) : new DateTimeImmutable;

        return [new TrackingUpdate($trackingNumber, "{$trackingNumber}:{$code}:".$at->getTimestamp(), (string) $code, self::STATES[$code] ?? null, $at)];
    }

    public function reschedule(?CourierAccount $account, string $trackingNumber, DateTimeImmutable $day): void
    {
        $this->read(fn (): Response => $this->client($this->need($account))->patch('/deliveries/business/'.rawurlencode($trackingNumber), ['scheduledDate' => $day->format('Y-m-d')]));
    }

    public function updateAddress(?CourierAccount $account, string $trackingNumber, array $address): void
    {
        $this->read(fn (): Response => $this->client($this->need($account))->patch('/deliveries/business/'.rawurlencode($trackingNumber), ['dropOffAddress' => self::address($address)]));
    }

    public function settlements(?CourierAccount $account, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        throw UnsupportedByCourier::of($this->key(), CourierCapability::Settlements);
    }

    public function verifyWebhook(string $body, array $headers, ?string $secret = null): void
    {
        $given = $headers['authorization'] ?? null;
        $given = is_array($given) ? ($given[0] ?? null) : $given;
        $given = is_string($given) ? preg_replace('/^Bearer\s+/i', '', trim($given)) : null;
        if ($secret === null || $secret === '' || ! is_string($given) || ! hash_equals($secret, $given)) {
            throw new InvalidWebhook('The authorization does not match.', unauthorized: true);
        }
    }

    public function parseWebhook(array $payload): array
    {
        // one state change per call; a list is accepted too
        $events = array_is_list($payload) ? $payload : [$payload];
        if ($events === [] || count($events) > 100) {
            throw new InvalidWebhook('Expected a delivery state change.');
        }
        $updates = [];
        foreach ($events as $e) {
            $tracking = is_array($e) ? ($e['trackingNumber'] ?? null) : null;
            $state = is_array($e) ? ($e['state'] ?? null) : null;
            $tracking = is_int($tracking) ? (string) $tracking : $tracking;
            if (! is_string($tracking) || $tracking === '' || strlen($tracking) > 64 || ! is_int($state)) {
                throw new InvalidWebhook('Each event needs a trackingNumber and a numeric state.');
            }
            $stamp = is_array($e) && is_numeric($e['timeStamp'] ?? null) ? (int) $e['timeStamp'] : null;
            $at = $stamp !== null ? (new DateTimeImmutable)->setTimestamp(intdiv($stamp, $stamp > 9999999999 ? 1000 : 1)) : new DateTimeImmutable;
            $updates[] = new TrackingUpdate($tracking, "{$tracking}:{$state}:".$at->getTimestamp(), (string) $state, self::STATES[$state] ?? null, $at);
        }

        return $updates;
    }

    private function create(ShipmentRequest $request, CourierAccount $account, int $type): BookedShipment
    {
        [$first, $last] = array_pad(explode(' ', trim($request->customerName) !== '' ? trim($request->customerName) : '-', 2), 2, '-');
        $body = array_filter([
            'type' => $type,
            'specs' => ['packageDetails' => ['itemsCount' => $request->pieces, 'description' => mb_substr($request->description ?? $request->reference, 0, 200)]],
            'notes' => $request->notes === null ? null : mb_substr($request->notes, 0, 300),
            'cod' => $type === self::TYPE_SEND ? round($request->codAmount / 100, 2) : 0,
            'dropOffAddress' => self::address($request->address),
            'businessReference' => $request->reference,
            'receiver' => ['firstName' => $first, 'lastName' => $last, 'phone' => $request->customerPhone],
            'businessLocationId' => $account->credential('business_location_id') !== '' ? $account->credential('business_location_id') : null,
        ], fn (mixed $v): bool => $v !== null);
        // a short timeout: the booking is recorded only after this answer (outside any transaction); the key goes along
        // so a retry of the same booking can be recognised (Bosta's documentation names no idempotency header: the
        // header is harmless where it is ignored, and the order number is the businessReference either way)
        $client = $this->client($account)->timeout(10);
        if ($request->idempotencyKey !== null) {
            $client = $client->withHeaders(['Idempotency-Key' => $request->idempotencyKey]);
        }
        $data = $this->read(fn (): Response => $client->post('/deliveries?apiVersion=1', $body));
        $delivery = is_array($data['data'] ?? null) ? $data['data'] : [];
        $tracking = $delivery['trackingNumber'] ?? null;
        $tracking = is_int($tracking) ? (string) $tracking : $tracking;
        if (! is_string($tracking) || $tracking === '') {
            throw new CourierRequestFailed('Bosta did not return a tracking number.');
        }

        return new BookedShipment($tracking, 'https://bosta.co/tracking-shipments?shipment-number='.rawurlencode($tracking));
    }

    /**
     * @param  array<string, string|null>  $address
     * @return array<string, string>
     */
    private static function address(array $address): array
    {
        $governorate = Governorate::tryFrom((string) ($address['governorate'] ?? ''));

        return array_filter([
            'city' => $governorate?->nameEn(),
            'districtName' => $address['area'] ?? null,
            'firstLine' => $address['street'] ?? $address['raw'] ?? null,
            'secondLine' => $address['landmark'] ?? null,
            'buildingNumber' => $address['building'] ?? null,
            'floor' => $address['floor'] ?? null,
            'apartment' => $address['apartment'] ?? null,
        ], fn (?string $v): bool => $v !== null && $v !== '');
    }

    private function client(CourierAccount $account): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('trik.couriers.bosta.base_url', 'https://app.bosta.co/api/v2'), '/'))
            ->withHeaders(['Authorization' => $account->credential('api_key')])
            ->acceptJson()->asJson()->timeout(15)->connectTimeout(5);
    }

    /**
     * @param  \Closure(): Response  $call
     * @return array<string, mixed>
     */
    private function read(\Closure $call): array
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new CourierRequestFailed('Bosta did not answer.', unreachable: true);
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new CourierRequestFailed('Bosta refused the API key.');
        }
        if ($response->serverError()) {
            throw new CourierRequestFailed('Bosta did not answer: HTTP '.$response->status(), unreachable: true);
        }
        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || ($data['success'] ?? true) === false) {
            $message = is_array($data) && is_string($data['message'] ?? null) ? mb_substr($data['message'], 0, 120) : 'HTTP '.$response->status();
            throw new CourierRequestFailed('Bosta refused the request: '.$message);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    private function need(?CourierAccount $account): CourierAccount
    {
        return $account ?? throw new CourierRequestFailed('Connect a Bosta account first.');
    }
}
