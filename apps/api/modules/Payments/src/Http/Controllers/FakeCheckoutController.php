<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Payments\Application\Contracts\DepositEvent;
use Modules\Payments\Application\DepositGateways;
use Modules\Payments\Application\Deposits;
use Modules\Payments\Domain\DepositStatus;
use Modules\Payments\Infrastructure\Models\Deposit;

/**
 * FAKE gateway page (#191): what a deposit link opens while no real gateway is connected. Local, tests and demos only:
 * refused in production and where `deposit_links` is off (404). No JavaScript: two forms, Pay and Fail.
 */
final class FakeCheckoutController
{
    public function show(string $token, Deposits $deposits, TenantContext $tenant, DepositGateways $gateways): Response
    {
        $deposit = $this->find($token, $deposits, $tenant, $gateways);

        return $this->page($deposit === null ? null : sprintf('%s %s', number_format($deposit->amount / 100, 2), e($deposit->currency)), null, $token);
    }

    public function complete(Request $request, string $token, Deposits $deposits, TenantContext $tenant, DepositGateways $gateways): Response
    {
        $key = 'fake-deposit:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response('Too many attempts.', 429, ['Content-Type' => 'text/plain', 'Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        $result = $request->input('result');
        if (! in_array($result, ['paid', 'failed'], true)) {
            return response('Choose Pay or Fail.', 422, ['Content-Type' => 'text/plain']);
        }
        $deposit = $this->find($token, $deposits, $tenant, $gateways);
        if ($deposit === null) {
            return $this->page(null, null, $token);
        }
        $deposits->gatewayEvent('fake', new DepositEvent($deposit->id, $result === 'paid', 'fake_'.$deposit->id));

        return $this->page(null, $result === 'paid' ? 'Paid (fake). You can close this page.' : 'Payment failed (fake).', $token);
    }

    private function find(string $token, Deposits $deposits, TenantContext $tenant, DepositGateways $gateways): ?Deposit
    {
        $route = $deposits->byToken($token);
        if ($route === null || $gateways->forLinks($route['workspace_id'])?->name() !== 'fake') {
            return null;
        }

        return $tenant->run($route['workspace_id'], fn (): ?Deposit => Deposit::query()->whereKey($route['deposit_id'])
            ->where('gateway', 'fake')->where('status', DepositStatus::Requested)->first());
    }

    private function page(?string $amount, ?string $done, string $token): Response
    {
        if ($amount === null && $done === null) {
            return response('<!doctype html><title>Not found</title><p>This payment link is not valid any more.</p>', 404, self::HEADERS);
        }
        $action = '/v1/pay/fake/'.rawurlencode($token);
        $body = $done !== null ? '<p>'.e($done).'</p>' : '<h1>FAKE payment gateway</h1><p>No money moves. Deposit: '.$amount.'</p>'
            .'<form method="post" action="'.e($action).'"><button name="result" value="paid">Pay</button> <button name="result" value="failed">Fail</button></form>';

        return response('<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Fake payment</title>'.$body, 200, self::HEADERS);
    }

    private const array HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Content-Security-Policy' => "default-src 'none'; form-action 'self'; frame-ancestors 'none'",
        'Cache-Control' => 'no-store',
        'X-Robots-Tag' => 'noindex',
    ];
}
