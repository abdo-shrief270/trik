<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Payments\Application\Contracts\GatewayEvent;
use Modules\Payments\Application\PaymentLinks;
use Modules\Payments\Infrastructure\AccountRouter;
use Modules\Payments\Infrastructure\Models\PaymentLink;

/**
 * FAKE: the payment page of a link on the fake gateway account (#205): Pay and Fail buttons that report what the
 * customer chose as the gateway's webhook would. Never in production (the fake gateway isn't offered there), and only
 * for open links on a `fake` account. The token is the link's secret (only its hash is kept).
 */
final class LinkPage
{
    public function show(string $token, AccountRouter $router, TenantContext $tenant): Response
    {
        $link = $this->find($token, $router, $tenant);

        return $this->page($link === null ? null : sprintf('%s %s', number_format($link->amount / 100, 2), e($link->currency)), null, $token);
    }

    public function complete(Request $request, string $token, AccountRouter $router, TenantContext $tenant, PaymentLinks $links): Response
    {
        $key = 'fake-link:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return response('Too many attempts.', 429, ['Content-Type' => 'text/plain', 'Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
        $result = $request->input('result');
        if (! in_array($result, [GatewayEvent::PAID, GatewayEvent::FAILED], true)) {
            return response('Choose Pay or Fail.', 422, ['Content-Type' => 'text/plain']);
        }
        $link = $this->find($token, $router, $tenant);
        if ($link === null || $link->account_id === null) {
            return $this->page(null, null, $token);
        }
        $tenant->run($link->workspace_id, fn (): string => $links->event((string) $link->account_id, 'fake', new GatewayEvent(
            'page:'.Str::uuid7(), $link->id, $result, 'fake_tx_'.substr(hash('sha256', $link->id), 0, 16), $link->amount, $link->currency,
        )));

        return $this->page(null, $result === GatewayEvent::PAID ? 'Paid (fake). You can close this page.' : 'Payment failed (fake). You can try again.', $token);
    }

    private function find(string $token, AccountRouter $router, TenantContext $tenant): ?PaymentLink
    {
        if (app()->environment('production') || preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }
        $hash = hash('sha256', $token);
        $ws = $router->workspaceOfToken($hash);

        return $ws === null ? null : $tenant->run($ws, fn (): ?PaymentLink => PaymentLink::query()->where('token_hash', $hash)
            ->where('provider', 'fake')->where('status', 'open')->where('expires_at', '>', now())->first());
    }

    private function page(?string $amount, ?string $done, string $token): Response
    {
        if ($amount === null && $done === null) {
            return response('<!doctype html><title>Not found</title><p>This payment link is not valid any more.</p>', 404, self::HEADERS);
        }
        $action = '/v1/pay/link/'.rawurlencode($token);
        $body = $done !== null ? '<p>'.e($done).'</p>' : '<h1>FAKE payment gateway</h1><p>No money moves. Amount: '.$amount.'</p>'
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
