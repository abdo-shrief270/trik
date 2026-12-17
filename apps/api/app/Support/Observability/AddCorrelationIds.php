<?php

declare(strict_types=1);

namespace App\Support\Observability;

use App\Support\Tenancy\TenantContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Adds what joins a log line to the rest (#31): the active workspace (TenantContext), and the trace and span ids
 * (TraceContext). The request id comes from Laravel's Context (RequestId), which also reaches the request's queued
 * jobs. Resolved at log time with app(): Octane-safe, and a job's lines get the job's workspace.
 */
final class AddCorrelationIds implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $extra = $record->extra;
        $app = app();

        if ($app->resolved(TenantContext::class)) {
            $workspace = $app->make(TenantContext::class)->id();
            if ($workspace !== null) {
                $extra['workspace_id'] ??= $workspace;
            }
        }
        if ($app->bound(TraceContext::class) && $app->resolved(TraceContext::class)) {
            $trace = $app->make(TraceContext::class);
            if ($trace->active()) {
                $extra['trace_id'] = $trace->traceId;
                $extra['span_id'] = $trace->spanId;
            }
        }

        return $record->with(extra: $extra);
    }
}
