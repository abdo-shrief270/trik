<?php

declare(strict_types=1);

use Modules\Payments\Application\Contracts\GatewayAccount;
use Modules\Payments\Application\Contracts\GatewayEvent;
use Modules\Payments\Application\Contracts\InvalidGatewayWebhook;
use Modules\Payments\Infrastructure\Gateways\PaymobGateway;

/*
 * Paymob's transaction callback as its public docs describe it (UNTESTED AGAINST THE LIVE API): the refunded amount on a
 * refunded transaction is the running total, so the event carries the total and its key includes it.
 */

/** @param array<string, mixed> $obj */
function paymobParse(array $obj): GatewayEvent
{
    $account = new GatewayAccount('acct', 'paymob', ['hmac_secret' => 'HMACSECRET'], '');

    return (new PaymobGateway)->parseWebhook($account, (string) json_encode(['type' => 'TRANSACTION', 'obj' => $obj]), [], ['hmac' => PaymobGateway::hmac($obj, 'HMACSECRET')]);
}

function paymobTransaction(array $overrides = []): array
{
    return array_replace(['id' => 901, 'amount_cents' => 95000, 'currency' => 'EGP', 'is_refunded' => false, 'is_voided' => false, 'pending' => false,
        'success' => true, 'refunded_amount_cents' => 0, 'order' => ['id' => 5, 'merchant_order_id' => 'link-1']], $overrides);
}

it('reads a payment, then each refund total as its own event, and a repeat of a total as the same event', function (): void {
    $paid = paymobParse(paymobTransaction());
    $first = paymobParse(paymobTransaction(['is_refunded' => true, 'refunded_amount_cents' => 20000]));
    $again = paymobParse(paymobTransaction(['is_refunded' => true, 'refunded_amount_cents' => '20000']));
    $more = paymobParse(paymobTransaction(['is_refunded' => true, 'refunded_amount_cents' => 50000]));

    expect([$paid->type, $paid->amount, $paid->eventKey])->toBe([GatewayEvent::PAID, 95000, '901:paid'])
        ->and([$first->type, $first->amount, $first->eventKey, $first->linkId, $first->transactionId])->toBe([GatewayEvent::REFUNDED, 20000, '901:refunded:20000', 'link-1', '901'])
        ->and($again->eventKey)->toBe($first->eventKey)
        ->and([$more->amount, $more->eventKey])->toBe([50000, '901:refunded:50000']);
});

it('reads a void as a refund of the whole payment', function (): void {
    $void = paymobParse(paymobTransaction(['is_voided' => true]));

    expect([$void->type, $void->amount, $void->eventKey])->toBe([GatewayEvent::REFUNDED, 95000, '901:voided']);
});

it('never guesses a refund total: missing, negative or not a number is refused', function (mixed $total): void {
    $obj = paymobTransaction(['is_refunded' => true, 'refunded_amount_cents' => $total]);
    if ($total === 'missing') {
        unset($obj['refunded_amount_cents']);
    }

    expect(fn () => paymobParse($obj))->toThrow(InvalidGatewayWebhook::class);
})->with(['missing', null, -1, '12.5', 'abc', '', 1.5]);

it('still refuses a forged callback', function (): void {
    $obj = paymobTransaction(['is_refunded' => true, 'refunded_amount_cents' => 1000]);
    $account = new GatewayAccount('acct', 'paymob', ['hmac_secret' => 'HMACSECRET'], '');
    $forged = [...$obj, 'amount_cents' => 1];

    expect(fn () => (new PaymobGateway)->parseWebhook($account, (string) json_encode(['obj' => $forged]), [], ['hmac' => PaymobGateway::hmac($obj, 'HMACSECRET')]))
        ->toThrow(InvalidGatewayWebhook::class);
});
