<?php

/*
 * Logs, traces and error tracking (#31). Everything here is off or local by default; nothing is sent anywhere until
 * its endpoint is set in the environment (no DSN, key or collector address is ever committed: the repository is public).
 * Runbook: docs/runbooks/observability.md.
 */
return [
    'logs' => [
        // `json`: one JSON object per line (Monolog JsonFormatter) on the log channels, for a log shipper. Anything else
        // keeps Laravel's line format. Production logs to stderr (LOG_CHANNEL=stderr): set LOG_FORMAT=json there.
        'format' => env('LOG_FORMAT', 'line'),
        // Emails, phone numbers and secret-looking keys (password, token, secret, authorization…) are masked in every
        // log record's message, context and extra (Redactor). On by default; turn off only on a developer machine.
        'redact' => (bool) env('LOG_REDACT', true),
    ],

    'tracing' => [
        // OTLP/HTTP (JSON) collector base URL, e.g. a local OpenTelemetry Collector sidecar (http://otel-collector:4318).
        // Empty = no spans are exported (trace ids still reach logs, responses and jobs for correlation).
        'endpoint' => env('OTEL_EXPORTER_OTLP_ENDPOINT'),
        // extra headers for the collector, `key=value,key2=value2` (the OTel convention), e.g. an API key
        'headers' => env('OTEL_EXPORTER_OTLP_HEADERS'),
        'service_name' => env('OTEL_SERVICE_NAME', 'trik-api'),
        // share of requests exported (0..1): an incoming `traceparent` keeps its trace id, but its sampled flag is not
        // followed (anyone can send one); a job follows the request that queued it
        'sample_ratio' => (float) env('OTEL_TRACES_SAMPLER_ARG', 0.1),
        'timeout' => (float) env('OTEL_EXPORTER_OTLP_TIMEOUT_SECONDS', 1.0),
    ],

    'errors' => [
        // A Sentry-compatible DSN (Sentry, GlitchTip, Bugsink…). Empty = errors only go to the log, as before.
        'dsn' => env('SENTRY_DSN'),
        'environment' => env('SENTRY_ENVIRONMENT', env('APP_ENV', 'production')),
        'release' => env('SENTRY_RELEASE', env('APP_RELEASE')),
        // at most this many events per minute per error (class, file and line), and this many in all: a flood (one bad
        // job failing millions of times) must not become millions of requests
        'per_error_per_minute' => (int) env('SENTRY_PER_ERROR_PER_MINUTE', 5),
        'per_minute' => (int) env('SENTRY_PER_MINUTE', 60),
        'timeout' => (float) env('SENTRY_TIMEOUT_SECONDS', 2.0),
    ],
];
