<?php

declare(strict_types=1);

use App\Support\Observability\TraceContext;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

it('continues the caller\'s trace and returns it in traceparent', function (): void {
    // the trace id is continued; the sampled flag is ours, not the caller's (anyone can send `-01`)
    config(['observability.tracing.sample_ratio' => 0.0]);
    $response = $this->getJson('/healthz', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'])->assertOk();

    expect($response->headers->get('traceparent'))->toMatch('/^00-4bf92f3577b34da6a3ce929d0e0e4736-[0-9a-f]{16}-00$/');
    $fresh = $this->getJson('/healthz')->headers->get('traceparent');
    expect($fresh)->toMatch('/^00-[0-9a-f]{32}-[0-9a-f]{16}-0[01]$/')->not->toContain('4bf92f3577b34da6a3ce929d0e0e4736');
});

it('hands the trace and the request id to the jobs a request queues', function (): void {
    Route::get('/_test/trace-job', function () {
        dispatch(function (): void { // a queued closure (sync queue: the payload, Context and job events are real)
            cache()->put('trace-job', ['trace' => app(TraceContext::class)->traceId, 'parent' => app(TraceContext::class)->parentSpanId, 'request_id' => Context::get('request_id')]);
        });

        return response()->json(['ok' => true]);
    });

    $response = $this->getJson('/_test/trace-job', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 'X-Request-Id' => 'req-trace-0001'])->assertOk();

    [, , $span] = explode('-', (string) $response->headers->get('traceparent'));
    $seen = cache()->get('trace-job');
    expect($seen['trace'])->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
        ->and($seen['parent'])->toBe($span) // the job is a child of the request's span
        ->and($seen['request_id'])->toBe('req-trace-0001');
});

it('exports the request span to the collector when one is set, and nothing otherwise', function (): void {
    Http::fake(['collector.test:4318/*' => Http::response([], 200)]);

    $this->getJson('/healthz', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'])->assertOk();
    Http::assertNothingSent();

    config(['observability.tracing.endpoint' => 'http://collector.test:4318', 'observability.tracing.headers' => 'x-api-key=abc', 'observability.tracing.sample_ratio' => 1.0]);
    $this->getJson('/healthz', ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'])->assertOk();

    Http::assertSent(function (HttpRequest $request): bool {
        $span = $request->data()['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
        $attributes = array_column($span['attributes'], 'value', 'key');

        return $request->url() === 'http://collector.test:4318/v1/traces'
            && $request->hasHeader('x-api-key', 'abc')
            && $span['traceId'] === '4bf92f3577b34da6a3ce929d0e0e4736'
            && $span['parentSpanId'] === '00f067aa0ba902b7'
            && $span['name'] === 'GET /healthz'
            && $attributes['http.response.status_code'] === ['intValue' => '200'];
    });
});
