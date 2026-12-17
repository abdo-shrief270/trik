<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends finished spans to an OpenTelemetry collector over OTLP/HTTP with JSON (#31; `<endpoint>/v1/traces`). No SDK
 * dependency: one small request per span, after the response (HTTP) or the job, with a short timeout, and never an
 * exception out of here. Point it at a collector next to the app (a sidecar): it batches, retries and forwards to
 * the tracing backend, and derives request and job metrics (rate, errors, duration) from the spans.
 */
final class SpanExporter
{
    public static function enabled(): bool
    {
        return trim((string) config('observability.tracing.endpoint')) !== '';
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $attributes
     */
    public function export(TraceContext $trace, string $name, int $kind, array $attributes, bool $error): void
    {
        if (! self::enabled() || ! $trace->active() || ! $trace->sampled) {
            return;
        }

        $span = array_filter([
            'traceId' => $trace->traceId,
            'spanId' => $trace->spanId,
            'parentSpanId' => $trace->parentSpanId,
            'name' => $name,
            'kind' => $kind, // 2 server, 5 consumer
            'startTimeUnixNano' => (string) $trace->startNs,
            'endTimeUnixNano' => (string) ((int) round(microtime(true) * 1_000_000) * 1000),
            'attributes' => self::attributes($attributes),
            'status' => ['code' => $error ? 2 : 1],
        ], fn (mixed $v): bool => $v !== null);

        $body = ['resourceSpans' => [[
            'resource' => ['attributes' => self::attributes([
                'service.name' => (string) config('observability.tracing.service_name', 'trik-api'),
                'deployment.environment' => (string) config('app.env'),
                'service.version' => (string) config('trik.ops.release', ''),
            ])],
            'scopeSpans' => [['scope' => ['name' => 'trik'], 'spans' => [$span]]],
        ]]];

        try {
            Http::timeout(max(0.2, (float) config('observability.tracing.timeout', 1.0)))
                ->withHeaders(self::headers())
                ->asJson()
                ->post(rtrim((string) config('observability.tracing.endpoint'), '/').'/v1/traces', $body);
        } catch (Throwable) {
            // tracing is best effort: a collector that is down never breaks a request or a job
        }
    }

    /**
     * @param  array<string, string|int|float|bool|null>  $attributes
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    private static function attributes(array $attributes): array
    {
        $out = [];
        foreach ($attributes as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $out[] = ['key' => $key, 'value' => match (true) {
                is_bool($value) => ['boolValue' => $value],
                is_int($value) => ['intValue' => (string) $value],
                is_float($value) => ['doubleValue' => $value],
                default => ['stringValue' => Redactor::text($value)],
            }];
        }

        return $out;
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        $headers = [];
        foreach (explode(',', (string) config('observability.tracing.headers')) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (trim($key) !== '') {
                $headers[trim($key)] = rawurldecode(trim($value));
            }
        }

        return $headers;
    }
}
