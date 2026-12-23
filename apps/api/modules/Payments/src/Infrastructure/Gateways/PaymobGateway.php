<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Modules\Payments\Application\Contracts\CreatedLink;
use Modules\Payments\Application\Contracts\GatewayAccount;
use Modules\Payments\Application\Contracts\GatewayCapability;
use Modules\Payments\Application\Contracts\GatewayEvent;
use Modules\Payments\Application\Contracts\GatewayRequestFailed;
use Modules\Payments\Application\Contracts\InvalidGatewayWebhook;
use Modules\Payments\Application\Contracts\LinkRequest;
use Modules\Payments\Application\Contracts\PaymentGateway;

/**
 * Paymob (Accept), on the seller's own account. **UNTESTED AGAINST THE LIVE API**: written against Paymob's public
 * documentation (the Intention API and the transaction-processed callback) and exercised only with HTTP fakes. Off
 * unless `PAYMENTS_PAYMOB_ENABLED`; never in a System Lab workspace.
 *
 * - Credentials (Paymob dashboard › Settings): `secret_key`, `public_key`, `integration_id` (the card or wallet
 *   integration, comma-separated for several) and `hmac_secret`.
 * - Link: `POST /v1/intention/` (`Authorization: Token <secret_key>`; amount in piastres, `special_reference` = Trik's
 *   link id, `notification_url` = the account's webhook URL) → `client_secret`; the customer opens
 *   `/unifiedcheckout/?publicKey=…&clientSecret=…`.
 * - Webhook: the transaction-processed callback (`{"type": "TRANSACTION", "obj": {…}}`) with `?hmac=`: HMAC-SHA512 with
 *   `hmac_secret` over the documented fields of `obj`, in order. `is_refunded` → refunded; `is_voided` → refunded in
 *   full (`amount_cents`); `success` (not pending) → paid; else failed. The link is `obj.order.merchant_order_id` (the
 *   intention's `special_reference`).
 * - Refund amounts are CUMULATIVE: on a refunded transaction `refunded_amount_cents` is everything refunded so far, not
 *   this refund. The event carries that total and its key includes it (`<id>:refunded:<total>`), so a repeated callback
 *   is a duplicate, a later partial refund (a higher total) is a new event, and PaymentLinks keeps the larger total
 *   (never a sum): nothing is counted twice, whatever the order. `refunded_amount_cents` is not among the fields Paymob's
 *   HMAC covers (`is_refunded` and `amount_cents` are): the total is capped at what was paid. A refund callback without
 *   it is refused (422), never guessed.
 * - Refunds: `POST /api/acceptance/void_refund/refund {transaction_id, amount_cents}`.
 */
final class PaymobGateway implements PaymentGateway
{
    /** The fields of `obj` the HMAC covers, in Paymob's order. */
    private const array HMAC_FIELDS = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id', 'integration_id',
        'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment', 'is_voided', 'order.id', 'owner',
        'pending', 'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success',
    ];

    public function key(): string
    {
        return 'paymob';
    }

    public function name(): string
    {
        return 'Paymob';
    }

    public function capabilities(): array
    {
        return [GatewayCapability::Refunds, GatewayCapability::PartialRefunds];
    }

    public function credentialRules(): array
    {
        return [
            'secret_key' => ['required', 'string', 'min:16', 'max:512'],
            'public_key' => ['required', 'string', 'min:8', 'max:256'],
            'integration_id' => ['required', 'string', 'regex:/^\d{1,12}(,\d{1,12}){0,4}$/'],
            'hmac_secret' => ['required', 'string', 'min:8', 'max:256'],
        ];
    }

    public function verifyAccount(GatewayAccount $account): void
    {
        // a zero-amount intention is refused by Paymob; reading the integration list needs another token type, so
        // the check is an intention for 1 piastre that is never shown to anyone (it expires unpaid)
        $this->intention($account, [
            'amount' => 100, 'currency' => 'EGP', 'payment_methods' => self::integrations($account),
            'items' => [], 'billing_data' => self::billing('Trik', '+201000000000'), 'special_reference' => 'trik-check-'.bin2hex(random_bytes(6)),
        ]);
    }

    public function createLink(GatewayAccount $account, LinkRequest $request): CreatedLink
    {
        $data = $this->intention($account, [
            'amount' => $request->amount,
            'currency' => $request->currency,
            'payment_methods' => self::integrations($account),
            'items' => [['name' => mb_substr($request->description, 0, 50), 'amount' => $request->amount, 'description' => mb_substr($request->description, 0, 255), 'quantity' => 1]],
            'billing_data' => self::billing($request->customerName, $request->customerPhone),
            'special_reference' => $request->linkId,
            'notification_url' => $request->notificationUrl,
            'expiration' => max(60, $request->expiresAt->getTimestamp() - time()),
        ]);
        $secret = $data['client_secret'] ?? null;
        if (! is_string($secret) || $secret === '') {
            throw new GatewayRequestFailed('Paymob did not return a client secret.');
        }
        $id = $data['id'] ?? $secret;

        return new CreatedLink(is_scalar($id) ? (string) $id : $secret, rtrim(self::base(), '/').'/unifiedcheckout/?'.http_build_query([
            'publicKey' => $account->credential('public_key'), 'clientSecret' => $secret,
        ]));
    }

    public function parseWebhook(GatewayAccount $account, string $body, array $headers, array $query): GatewayEvent
    {
        $data = json_decode($body, true);
        $obj = is_array($data) && is_array($data['obj'] ?? null) ? $data['obj'] : null;
        $given = $query['hmac'] ?? null;
        if ($obj === null || ! is_string($given) || $account->credential('hmac_secret') === ''
            || ! hash_equals(self::hmac($obj, $account->credential('hmac_secret')), strtolower($given))) {
            throw new InvalidGatewayWebhook('The HMAC does not match.', unauthorized: true);
        }
        $order = is_array($obj['order'] ?? null) ? $obj['order'] : [];
        $link = $order['merchant_order_id'] ?? null;
        $id = $obj['id'] ?? null;
        if (! is_string($link) || $link === '' || ! is_scalar($id)) {
            throw new InvalidGatewayWebhook('Expected a transaction with its merchant order id.');
        }
        $currency = is_string($obj['currency'] ?? null) ? $obj['currency'] : null;
        $paid = self::cents($obj['amount_cents'] ?? null);

        if (($obj['is_refunded'] ?? false) === true) {
            // the running total refunded on this transaction (cumulative), never this refund alone
            $total = self::cents($obj['refunded_amount_cents'] ?? null)
                ?? throw new InvalidGatewayWebhook('A refunded transaction without its refunded amount.');

            return new GatewayEvent("{$id}:refunded:{$total}", $link, GatewayEvent::REFUNDED, (string) $id, $total, $currency);
        }
        if (($obj['is_voided'] ?? false) === true) {
            // a void gives the whole payment back
            return new GatewayEvent("{$id}:voided", $link, GatewayEvent::REFUNDED, (string) $id, $paid, $currency);
        }
        $type = ($obj['success'] ?? false) === true && ($obj['pending'] ?? false) !== true ? GatewayEvent::PAID : GatewayEvent::FAILED;

        return new GatewayEvent("{$id}:{$type}", $link, $type, (string) $id, $paid, $currency);
    }

    /** An amount in piastres as Paymob sends it (an integer, sometimes as a string of digits). */
    private static function cents(mixed $value): ?int
    {
        return match (true) {
            is_int($value) && $value >= 0 => $value,
            is_string($value) && $value !== '' && strlen($value) <= 15 && ctype_digit($value) => (int) $value,
            default => null,
        };
    }

    public function refund(GatewayAccount $account, string $transactionId, int $amount, string $currency): string
    {
        $data = $this->read(fn (): Response => $this->client($account)->post('/api/acceptance/void_refund/refund', [
            'transaction_id' => $transactionId, 'amount_cents' => $amount,
        ]));
        $id = $data['id'] ?? null;

        return is_scalar($id) ? (string) $id : 'paymob_refund';
    }

    /**
     * The HMAC Paymob sends with a transaction callback.
     *
     * @param  array<string, mixed>  $obj
     */
    public static function hmac(array $obj, string $secret): string
    {
        $concat = '';
        foreach (self::HMAC_FIELDS as $path) {
            $value = $obj;
            foreach (explode('.', $path) as $part) {
                $value = is_array($value) ? ($value[$part] ?? null) : null;
            }
            $concat .= match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                is_scalar($value) => (string) $value,
                default => '',
            };
        }

        return hash_hmac('sha512', $concat, $secret);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function intention(GatewayAccount $account, array $body): array
    {
        return $this->read(fn (): Response => $this->client($account)->post('/v1/intention/', $body));
    }

    private function client(GatewayAccount $account): PendingRequest
    {
        return Http::baseUrl(self::base())
            ->withHeaders(['Authorization' => 'Token '.$account->credential('secret_key')])
            ->acceptJson()->asJson()->timeout(15)->connectTimeout(5);
    }

    private static function base(): string
    {
        return rtrim((string) config('payments.paymob.base_url', 'https://accept.paymob.com'), '/');
    }

    /** @return list<int> */
    private static function integrations(GatewayAccount $account): array
    {
        return array_values(array_map('intval', array_filter(explode(',', $account->credential('integration_id')), fn (string $v): bool => $v !== '')));
    }

    /** @return array<string, string> */
    private static function billing(string $name, string $phone): array
    {
        [$first, $last] = array_pad(explode(' ', trim($name) !== '' ? trim($name) : 'Customer', 2), 2, 'NA');

        // Paymob requires these fields; what Trik doesn't know is "NA", as its documentation says
        return ['first_name' => $first, 'last_name' => $last, 'phone_number' => $phone, 'email' => 'NA', 'street' => 'NA',
            'building' => 'NA', 'floor' => 'NA', 'apartment' => 'NA', 'city' => 'NA', 'country' => 'EG'];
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
            throw new GatewayRequestFailed('Paymob did not answer.', unreachable: true);
        }
        if ($response->serverError()) {
            throw new GatewayRequestFailed('Paymob did not answer: HTTP '.$response->status(), unreachable: true);
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new GatewayRequestFailed('Paymob refused the secret key.');
        }
        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            $detail = is_array($data) && is_string($data['detail'] ?? null) ? mb_substr($data['detail'], 0, 120) : 'HTTP '.$response->status();
            throw new GatewayRequestFailed('Paymob refused the request: '.$detail);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
