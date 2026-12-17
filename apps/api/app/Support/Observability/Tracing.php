<?php

declare(strict_types=1);

namespace App\Support\Observability;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Context;

/**
 * Traces for queued jobs (#31): each job starts a span, a child of the request (or job) that queued it when Laravel's
 * Context carried its `traceparent`, so a seller's click and the jobs it caused share one trace id in logs and in
 * the tracing backend. The span is exported when the job ends (SpanExporter, only with a collector set).
 */
final class Tracing
{
    public static function listen(Dispatcher $events): void
    {
        // Context is hydrated from the job's payload by Laravel's own JobProcessing listener, registered before this one
        $events->listen(JobProcessing::class, function (): void {
            $parent = Context::getHidden('traceparent');
            $trace = app(TraceContext::class);
            $trace->begin(is_string($parent) ? $parent : null, (float) config('observability.tracing.sample_ratio', 0.1));
            Context::addHidden('traceparent', $trace->traceparent());
        });
        $events->listen(JobProcessed::class, fn (JobProcessed $e) => self::finish($e->job->resolveName(), $e->job->getQueue(), $e->job->attempts(), false));
        $events->listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $e) => self::finish($e->job->resolveName(), $e->job->getQueue(), $e->job->attempts(), true));
    }

    private static function finish(string $job, string $queue, int $attempts, bool $failed): void
    {
        $trace = app(TraceContext::class);
        if (SpanExporter::enabled()) {
            app(SpanExporter::class)->export($trace, 'job '.$job, 5, [
                'messaging.system' => 'laravel-queue',
                'messaging.destination.name' => $queue,
                'trik.job' => $job,
                'trik.attempts' => $attempts,
                'trik.request_id' => is_string($id = Context::get('request_id')) ? $id : null,
            ], $failed);
        }

        // a job run inside a request (the sync queue) hands the request its own span back
        $trace->end();
        if ($trace->active()) {
            Context::addHidden('traceparent', $trace->traceparent());
        }
    }
}
