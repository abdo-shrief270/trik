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
    // Arabic-Indic digits, and a number written with spaces or dashes
    ['العميل ٠١٠١٢٣٤٥٦٧٨ اتصل', 'العميل ***678 اتصل'],
    ['call 010 1234 5678 or 0111-234-5679', 'call ***678 or ***679'],
    // secrets in text: a header, a query string, a quoted JSON body, a JWT
    ['Authorization: Bearer 12|abcdefghijklmnop', 'Authorization: Bearer [redacted]'],
    ['GET /callback?access_token=s3cr3t-val&state=ok', 'GET /callback?access_token=[redacted]&state=ok'],
    ['body {"client_secret":"abc123","ok":true}', 'body {"client_secret":"[redacted]","ok":true}'],
    // a JWT, assembled so the repository's secret scanner doesn't flag the fixture
    ['jwt '.'eyJ'.'hbGciOiJub25lIn0.'.'eyJ'.'zdWIiOiJ4In0.abcdefgh', 'jwt [redacted]'],
    ['tokens left: 5, password reset sent', 'tokens left: 5, password reset sent'],
]);

it('masks a logged exception whose message quotes personal data, and keeps the others as they are', function (): void {
    $leaky = new RuntimeException('insert failed', 0, new RuntimeException('duplicate key (phone)=(01012345678) for mona@example.com'));
    $out = Redactor::throwable($leaky);
    expect($out)->toBeArray()
        ->and($out['class'])->toBe(RuntimeException::class)
        ->and($out['previous']['message'])->toBe('duplicate key (phone)=(***678) for m***@example.com')
        ->and($out['trace'])->each->toBeString();

    $clean = new RuntimeException('connection refused');
    expect(Redactor::throwable($clean))->toBe($clean);
});

it('writes a WhatsApp message id as a short form of its own, whatever its key', function (): void {
    // without the app there is no APP_KEY: the form holds in this process
    $id = 'wamid.HBgMMjAxMDEyMzQ1Njc4FQIAEhgUM0VCMEM0MzFDMjZBMTkxNkUwN0EA'; // 201012345678 in base64
    $ref = Redactor::text($id);
    expect($ref)->toMatch('/^wamid_[a-p]{12}$/')
        ->and(Redactor::text("{$id} for 01012345678"))->toBe("{$ref} for ***678")
        ->and(Redactor::text($ref))->toBe($ref)
        ->and(Redactor::text(str_replace('EA', 'EB', $id)))->not->toBe($ref);

    // as a value, as a key, at any depth, and in an exception inside the context
    $out = Redactor::array(['ids' => [$id, 7], 'by_id' => [$id => ['status' => 'read']], 'failed' => ['why' => new RuntimeException("no {$id}")]]);
    expect($out['ids'])->toBe([$ref, 7])
        ->and($out['by_id'])->toBe([$ref => ['status' => 'read']])
        ->and($out['failed']['why']['message'])->toBe("no {$ref}");

    // and in the last of many exceptions, one before the other
    $chain = array_reduce(range(1, 8), fn (Throwable $e, int $i): Throwable => new RuntimeException("step {$i}", 0, $e), new RuntimeException($id));
    expect(json_encode(Redactor::throwable($chain)))->toStartWith('{"class"')->not->toContain('MjAxMDEyMzQ1Njc4');

    // however long a customer makes one
    expect(Redactor::text('wamid.'.str_repeat('Ab+/', 500_000).'!'))->toMatch('/^wamid_[a-p]{12}!$/');
});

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

    // from the internet: the trace id is continued, the sampled flag is not
    $t->start('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 0.0, followSampled: false);
    expect($t->traceId)->toBe('4bf92f3577b34da6a3ce929d0e0e4736')->and($t->sampled)->toBeFalse();
});
