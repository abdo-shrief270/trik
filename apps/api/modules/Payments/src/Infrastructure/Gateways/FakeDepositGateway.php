<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Gateways;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Payments\Application\Contracts\DepositEvent;
use Modules\Payments\Application\Contracts\DepositGateway;
use Modules\Payments\Application\Contracts\DepositLink;

/**
 * FAKE: a gateway that moves no money, for local work, tests and demos (#191). Refused in production whatever the
 * `deposit_links` flag says. Its link opens Trik's own page (`GET /v1/pay/fake/{token}`) with Pay and Fail buttons;
 * its webhook (`POST /webhooks/payments/fake`) takes `{"deposit_id", "status": "paid"|"failed", "amount"?, "currency"?}`
 * signed with `X-Fake-Signature: hex(hmac_sha256(body, secret))`, the secret being `payments.fake_secret` (or one
 * derived from APP_KEY).
 */
final class FakeDepositGateway implements DepositGateway
{
    public function name(): string
    {
        return 'fake';
    }

    public function usable(): bool
    {
        return ! app()->environment('production');
    }

    public function link(string $depositId, string $token, int $amount, string $currency, string $description): DepositLink
    {
        $this->guard();

        return new DepositLink('fake_'.$depositId, rtrim((string) config('app.url'), '/').'/v1/pay/fake/'.$token);
    }

    public function webhook(Request $request): DepositEvent
    {
        $this->guard();
        $body = $request->getContent();
        $signature = (string) $request->header('X-Fake-Signature', '');
        if ($signature === '' || ! hash_equals(self::sign($body), $signature)) {
            throw new InvalidArgumentException('Bad signature.');
        }
        $data = json_decode($body, true);
        if (! is_array($data) || ! is_string($data['deposit_id'] ?? null) || ! in_array($data['status'] ?? null, ['paid', 'failed'], true)) {
            throw new InvalidArgumentException('Unreadable body.');
        }

        return new DepositEvent($data['deposit_id'], $data['status'] === 'paid', 'fake_'.$data['deposit_id'],
            is_int($data['amount'] ?? null) ? $data['amount'] : null, is_string($data['currency'] ?? null) ? $data['currency'] : null);
    }

    public static function sign(string $body): string
    {
        $secret = (string) config('payments.fake_secret', '');

        return hash_hmac('sha256', $body, $secret !== '' ? $secret : hash_hmac('sha256', 'payments-fake-gateway', (string) config('app.key')));
    }

    private function guard(): void
    {
        if (! $this->usable()) {
            throw new InvalidArgumentException('The fake payment gateway is refused in production.');
        }
    }
}
