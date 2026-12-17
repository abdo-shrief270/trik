<?php

declare(strict_types=1);

use App\Support\Observability\Redactor;
use App\Support\Observability\TraceContext;

it('masks emails and phone numbers in text, and leaves ids, amounts and times alone', function (string $in, string $out): void {
    expect(Redactor::text($in))->toBe($out);
})->with([
    ['order for mona.ali@example.com', 'order for m***@example.com'],
    ['customer 01012345678 wrote', 'customer ***678 wrote'],
    ['customer 201012345678 wrote', 'customer ***678 wrote'],
    ['call +20 101 234 5678 now', 'call ***678 now'],
    ['UK +44 7700 900123', 'UK ***123'],
    ['order 01a2850a-7d2e-79fb-967a-29e2ddf7cdbc total 95000 at 1764150400', 'order 01a2850a-7d2e-79fb-967a-29e2ddf7cdbc total 95000 at 1764150400'],
    ['', ''],
]);

it('masks whatever sits under a secret-looking key, at any depth', function (): void {
    $out = Redactor::array([
        'password' => 'hunter22', 'api_key' => 'k', 'Authorization' => 'Bearer x', 'cf-turnstile-response' => 'tok', 'access_token' => 'a',
        'nested' => ['client_secret' => 's', 'phone' => '01112345678', 'otp' => '123456', 'footprint' => 'kept', 'tokens' => null],
        'has_password' => true, 'count' => 3,
    ]);

    expect($out)->toBe([
        'password' => '[redacted]', 'api_key' => '[redacted]', 'Authorization' => '[redacted]', 'cf-turnstile-response' => '[redacted]', 'access_token' => '[redacted]',
        'nested' => ['client_secret' => '[redacted]', 'phone' => '***678', 'otp' => '[redacted]', 'footprint' => 'kept', 'tokens' => null],
        'has_password' => true, 'count' => 3,
    ]);
});

it('continues a valid W3C traceparent and starts a new trace otherwise', function (): void {
    $t = new TraceContext;
    $t->start('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 0.0);
    expect($t->traceId)->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
        ->and($t->parentSpanId)->toBe('00f067aa0ba902b7')
        ->and($t->sampled)->toBeTrue()
        ->and($t->spanId)->toMatch('/^[0-9a-f]{16}$/')
        ->and($t->traceparent())->toBe("00-4bf92f3577b34da6a3ce929d0e0e4736-{$t->spanId}-01");

    foreach (['garbage', '00-00000000000000000000000000000000-00f067aa0ba902b7-01', '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01', null] as $bad) {
        $t->start($bad, 0.0);
        expect($t->traceId)->toMatch('/^[0-9a-f]{32}$/')->not->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
            ->and($t->parentSpanId)->toBeNull()
            ->and($t->sampled)->toBeFalse();
    }
    $t->start(null, 1.0);
    expect($t->sampled)->toBeTrue();
});
