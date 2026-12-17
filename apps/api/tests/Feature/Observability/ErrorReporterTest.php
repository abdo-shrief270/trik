<?php

declare(strict_types=1);

use App\Support\Observability\ErrorReporter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;

/** The JSON event inside a Sentry envelope (three lines: envelope header, item header, event). */
function sentryEvent(Request $request): array
{
    return json_decode(explode("\n", $request->body())[2], true);
}

it('reads a Sentry DSN into its envelope endpoint, and refuses a malformed one', function (): void {
    config(['observability.errors.dsn' => 'https://abc123@o1.ingest.example.com/42']);
    expect(ErrorReporter::dsn())->toBe(['key' => 'abc123', 'endpoint' => 'https://o1.ingest.example.com/api/42/envelope/']);
    config(['observability.errors.dsn' => 'http://key@glitchtip.local:8000/errors/7']);
    expect(ErrorReporter::dsn())->toBe(['key' => 'key', 'endpoint' => 'http://glitchtip.local:8000/errors/api/7/envelope/']);
    foreach (['', 'not a dsn', 'https://host/1', 'ftp://k@host/1', 'https://k@host/'] as $bad) {
        config(['observability.errors.dsn' => $bad]);
        expect(ErrorReporter::dsn())->toBeNull();
    }
});

it('sends nothing without a DSN', function (): void {
    Http::fake();
    config(['observability.errors.dsn' => null]);

    report(new RuntimeException('boom'));

    Http::assertNothingSent();
});

it('sends a scrubbed event with the correlation ids, and no request details', function (): void {
    Http::fake(['errors.example.com/*' => Http::response(['id' => 'x'])]);
    config(['observability.errors.dsn' => 'https://pubkey@errors.example.com/9', 'observability.errors.release' => 'v1.8.0']);
    Context::add('request_id', 'req-12345678');
    $owner = ownerWithWorkspace();

    inWs($owner['workspace'], fn () => report(new RuntimeException('could not reach mona@example.com at 01012345678', previous: new LogicException('inner'))));

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($owner): bool {
        $event = sentryEvent($request);
        $values = $event['exception']['values'];

        return $request->url() === 'https://errors.example.com/api/9/envelope/'
            && str_contains($request->header('X-Sentry-Auth')[0], 'sentry_key=pubkey')
            && $values[1]['type'] === RuntimeException::class
            && $values[1]['value'] === 'could not reach m***@example.com at ***678'
            && $values[0]['type'] === LogicException::class
            && ! str_contains($request->body(), '01012345678') && ! str_contains($request->body(), 'mona@')
            && $event['tags']['request_id'] === 'req-12345678'
            && $event['tags']['workspace_id'] === $owner['workspace']
            && $event['release'] === 'v1.8.0'
            && ! array_key_exists('args', end($values[1]['stacktrace']['frames']))
            && ! isset($event['request']['headers']) && ! isset($event['request']['data']);
    });
});

it('rate limits a flood of the same error', function (): void {
    Http::fake();
    config(['observability.errors.dsn' => 'https://k@errors.example.com/1', 'observability.errors.per_error_per_minute' => 3]);

    foreach (range(1, 10) as $_) {
        report(new RuntimeException('same place')); // same class, file and line
    }

    Http::assertSentCount(3);
});

it('reports server errors, never client errors', function (): void {
    Http::fake();
    config(['observability.errors.dsn' => 'https://k@errors.example.com/1']);

    $this->getJson('/v1/auth/me')->assertUnauthorized();

    Http::assertNothingSent();
});

it('never throws when the tracker is down', function (): void {
    Http::fake(fn () => throw new ConnectionException('down'));
    config(['observability.errors.dsn' => 'https://k@errors.example.com/1']);

    report(new RuntimeException('boom'));

    expect(true)->toBeTrue();
});
