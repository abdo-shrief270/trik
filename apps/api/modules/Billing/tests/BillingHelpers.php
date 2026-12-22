<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Addresses\Domain\Address;
use Modules\Billing\Application\BillingCycle;
use Modules\Billing\Infrastructure\Gateways\FakeGateway;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;

/** A store order entering Trik now (placed $placedDaysAgo days ago). */
function billOrder(string $ws, string $id, int $placedDaysAgo = 0): string
{
    return inWs($ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, $id, '#'.$id,
        '0101234'.str_pad((string) (crc32($id) % 10000), 4, '0'), 'C', new Address(raw: 'x'), [new OrderItemInput('x', 1, 50000)],
        now()->subDays($placedDaysAgo)))->id);
}

/**
 * An order on the meter whose confirmation isn't decided yet (in flight: the engine's gate is still to run for it). With
 * the engine off (these tests), a new order is not sent for confirmation and, with cap or block, is marked `unsent`.
 */
function billOrderInFlight(string $ws, string $id): string
{
    $order = billOrder($ws, $id);
    inWs($ws, fn () => DB::table('billing_usage')->where('order_id', $order)->update(['gate' => null]));

    return $order;
}

/** @param array<string, string> $headers */
function billPost(array $headers, string $path, array $body = []): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson($path, $body);
}

/** @return array{invoices: int, charges: int, notices: int} */
function billCycle(string $ws): array
{
    return inWs($ws, fn (): array => app(BillingCycle::class)->run());
}

/** Pays an open invoice through the fake checkout. */
function billPay(array $headers, string $invoiceId, bool $save = true, string $outcome = 'paid'): TestResponse
{
    $checkout = billPost($headers, "/v1/billing/invoices/{$invoiceId}/pay")->assertOk()->json('data');

    return billPost($headers, "/v1/billing/payments/{$checkout['payment_id']}/fake-complete", ['outcome' => $outcome, 'save_method' => $save]);
}

function billWebhook(array $payload, ?string $signature = null): TestResponse
{
    $body = json_encode($payload, JSON_THROW_ON_ERROR);
    app('auth')->forgetGuards();

    return test()->flushHeaders()->call('POST', '/webhooks/billing/fake', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $signature ?? FakeGateway::sign($body),
    ], $body);
}
