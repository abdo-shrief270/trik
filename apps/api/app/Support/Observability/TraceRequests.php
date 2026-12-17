<?php

declare(strict_types=1);

namespace App\Support\Observability;

use App\Support\Http\RequestId;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts the request's trace (#31): continues a valid incoming `traceparent` (W3C) or starts one, returns it in the
 * `traceparent` response header, and hands it to the jobs the request queues (Laravel's Context, hidden: it isn't
 * logged twice). After the response, the span goes to the collector when one is set (SpanExporter).
 */
final class TraceRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $trace = app(TraceContext::class);
        // the trace id is continued; the sampling decision is ours (anyone can send `traceparent` with sampled=01)
        $trace->start($request->headers->get('traceparent'), (float) config('observability.tracing.sample_ratio', 0.1), followSampled: false);
        Context::addHidden('traceparent', $trace->traceparent());

        $response = $next($request);
        $response->headers->set('traceparent', (string) $trace->traceparent());

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! SpanExporter::enabled()) {
            return;
        }

        $trace = app(TraceContext::class);
        $route = $request->route();
        $uri = is_object($route) && method_exists($route, 'uri') ? '/'.ltrim((string) $route->uri(), '/') : 'unmatched';
        $status = $response->getStatusCode();
        $workspace = app()->resolved(TenantContext::class) ? app(TenantContext::class)->id() : null;

        app(SpanExporter::class)->export($trace, $request->getMethod().' '.$uri, 2, [
            'http.request.method' => $request->getMethod(),
            'http.route' => $uri,
            'http.response.status_code' => $status,
            'trik.request_id' => RequestId::of($request),
            'trik.workspace_id' => $workspace,
        ], $status >= 500);
    }
}
