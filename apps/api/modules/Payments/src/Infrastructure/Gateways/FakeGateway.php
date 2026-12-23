<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Gateways;

use Illuminate\Support\Facades\Cache;
use Modules\Payments\Application\Contracts\CreatedLink;
use Modules\Payments\Application\Contracts\GatewayAccount;
use Modules\Payments\Application\Contracts\GatewayCapability;
use Modules\Payments\Application\Contracts\GatewayEvent;
use Modules\Payments\Application\Contracts\GatewayRequestFailed;
use Modules\Payments\Application\Contracts\InvalidGatewayWebhook;
use Modules\Payments\Application\Contracts\LinkRequest;
use Modules\Payments\Application\Contracts\PaymentGateway;

/**
 * FAKE: a seller gateway account that moves no money, for tests, local work and the System Lab (#205). Never usable in
 * production (`PaymentGateways`).
 *
 * - Credentials: `api_key` (8–128 characters). `invalid-key` fails the account check; a key starting with `fail` makes
 *   every call fail like a gateway that is down.
 * - Links open Trik's own page `GET /v1/pay/link/{token}` (Pay / Fail buttons).
 * - Webhooks (`POST /webhooks/payments/fake/{account}`) take
 *   `{"id": "evt", "link_id": "…", "type": "paid"|"failed"|"refunded", "transaction_id"?, "amount"?, "currency"?}`
 *   signed `X-Fake-Signature: hex(hmac_sha256(body, the account's webhook secret))`. For `refunded`, `amount` is the
 *   total refunded so far (cumulative, as Paymob reports it), none meaning all of it.
 * - Refunds (all or part) answer `fake_rf_…`; tests read them with `refunds()`.
 */
final class FakeGateway implements PaymentGateway
{
    public function key(): string
    {
        return 'fake';
    }

    public function name(): string
    {
        return 'Fake gateway';
    }

    public function capabilities(): array
    {
        return [GatewayCapability::Refunds, GatewayCapability::PartialRefunds];
    }

    public function credentialRules(): array
    {
        return ['api_key' => ['required', 'string', 'min:8', 'max:128']];
    }

    public function verifyAccount(GatewayAccount $account): void
    {
        $this->down($account);
        if ($account->credential('api_key') === 'invalid-key') {
            throw new GatewayRequestFailed('The gateway refused the API key.');
        }
    }

    public function createLink(GatewayAccount $account, LinkRequest $request): CreatedLink
    {
        $this->down($account);

        return new CreatedLink('fake_'.$request->linkId, rtrim((string) config('app.url'), '/').'/v1/pay/link/'.$request->token);
    }

    public function parseWebhook(GatewayAccount $account, string $body, array $headers, array $query): GatewayEvent
    {
        $given = $headers['x-fake-signature'] ?? null;
        $given = is_array($given) ? ($given[0] ?? null) : $given;
        if (! is_string($given) || $account->webhookSecret === '' || ! hash_equals(self::sign($body, $account->webhookSecret), $given)) {
            throw new InvalidGatewayWebhook('Bad signature.', unauthorized: true);
        }
        $data = json_decode($body, true);
        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['link_id'] ?? null)
            || ! in_array($data['type'] ?? null, [GatewayEvent::PAID, GatewayEvent::FAILED, GatewayEvent::REFUNDED], true)) {
            throw new InvalidGatewayWebhook('Expected id, link_id and type.');
        }

        return new GatewayEvent(mb_substr($data['id'], 0, 128), $data['link_id'], $data['type'],
            is_string($data['transaction_id'] ?? null) ? mb_substr($data['transaction_id'], 0, 64) : null,
            is_int($data['amount'] ?? null) ? $data['amount'] : null,
            is_string($data['currency'] ?? null) ? $data['currency'] : null);
    }

    public function refund(GatewayAccount $account, string $transactionId, int $amount, string $currency): string
    {
        $this->down($account);
        $ref = 'fake_rf_'.substr(hash('sha256', $transactionId.'|'.$amount.'|'.microtime()), 0, 16);
        $key = 'payments:fake:refunds:'.$transactionId;
        Cache::put($key, [...(array) Cache::get($key, []), [$amount, $currency, $ref]], 3600);

        return $ref;
    }

    public static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    /** @return list<array{0: int, 1: string, 2: string}> the refunds asked for a transaction (tests) */
    public static function refunds(string $transactionId): array
    {
        /** @var list<array{0: int, 1: string, 2: string}> */
        return array_values((array) Cache::get('payments:fake:refunds:'.$transactionId, []));
    }

    private function down(GatewayAccount $account): void
    {
        if (str_starts_with($account->credential('api_key'), 'fail')) {
            throw new GatewayRequestFailed('The gateway did not answer.', unreachable: true);
        }
    }
}
