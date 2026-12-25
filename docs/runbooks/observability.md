# Logs, traces and error tracking (#31)

All of it is in the app (`apps/api/app/Support/Observability`, `config/observability.php`); nothing is sent anywhere
until its endpoint is set. No DSN, key or collector address is ever committed (the repository is public): they live
in the Ansible vault.

## Logs

- **Where:** production logs to stderr (`LOG_CHANNEL=stderr`): `docker compose logs api worker scheduler`.
- **Format:** `LOG_FORMAT=json` (the Ansible default) writes one JSON object per line (`message`, `context`, `level_name`,
  `datetime`, `extra`) for a log shipper; anything else keeps Laravel's line format (local development).
- **Correlation ids** on every line, in `extra`:
  - `request_id`: the `X-Request-Id` of the request (returned in every response and in every error body, so a seller's
    screenshot leads here); **carried into the jobs that request queued** (Laravel's Context), so a click and its jobs
    share it;
  - `workspace_id`: the workspace active when the line was written (a job's own workspace);
  - `trace_id`, `span_id`: the W3C trace (below).
- **Masking** (`LOG_REDACT`, on by default): emails become `m***@example.com`, phone numbers `***678`, and anything under
  a secret-looking key (`password`, `token`, `secret`, `authorization`, `cookie`, `api_key`, `credentials`, `otp`…)
  becomes `[redacted]`, in the message, the context and `extra`; in text also `Bearer …` credentials, `token=…` or
  `"password": "…"` pairs and JWTs; Arabic-Indic digits are read as Western ones. A logged exception whose message
  quotes personal data (a database error with its bindings) is written with the masked message and its frames' files
  and lines. Still: never put personal data in exception messages you throw (the error tracker scrubs messages too).

- **WhatsApp message ids** (`wamid.…`) hold the customer's phone number in base64, so a log, the error tracker and HQ's failed jobs never show one:
  they show `wamid_` and 12 letters, the same ones for the same message. From an id in the database to its lines:
  `php artisan tinker --execute="echo App\Support\Observability\Redactor::messageIds('wamid.…');"`, then `grep` for the answer.
  The short form is an HMAC with `APP_KEY`: a plain hash could be tried out number by number, or matched with an id known from elsewhere. It changes when
  `APP_KEY` does. The Go dispatcher has `APP_KEY` and writes the same form; `webhook-intake` and `message-writer` don't, and
  make a key of their own at each start. Of an id that was cut at its beginning (PostgreSQL quotes the 50 characters before a mistake in a JSON), the number in it becomes `***`.

Find everything about one seller's error: `docker compose logs --since 1h api worker | grep '<request id>'`.

## Traces (OpenTelemetry)

- Every request continues a valid incoming `traceparent` (W3C) or starts a trace, returns `traceparent` in the response,
  and hands it to the jobs it queues: a job's span is a child of the request's.
- **Export** is off until `OTEL_EXPORTER_OTLP_ENDPOINT` is set: then each sampled request's and job's span is sent over
  OTLP/HTTP (JSON, `<endpoint>/v1/traces`) after the response (or the job), with a 1-second timeout, never failing the
  request. `OTEL_TRACES_SAMPLER_ARG` (default 0.1) samples requests; an incoming `traceparent` keeps its trace id but
  not its sampled flag (anyone can send one), and a job follows the request that queued it.
  `OTEL_EXPORTER_OTLP_HEADERS` (`key=value,…`) for a hosted backend's key.
- **Recommended setup:** an OpenTelemetry Collector next to the app (a compose service on the internal network, not
  exposed) that batches, retries and forwards to the tracing backend of choice, and derives **request and job metrics**
  (rate, errors, duration per route and job) with its span-metrics connector. Queue depth, scheduler health and
  failed jobs are already in HQ → Health and alerted by `platform:watch` ([`ops-alerts.md`](ops-alerts.md)).
- Attributes: `http.request.method`, `http.route` (the route pattern, never the path's ids), `http.response.status_code`,
  `trik.request_id`, `trik.workspace_id`; jobs: `trik.job`, `messaging.destination.name` (the queue), `trik.attempts`.

## Error tracking (Sentry-compatible)

- Off until `SENTRY_DSN` is set (Sentry, GlitchTip, Bugsink: anything that takes Sentry's envelope endpoint).
  `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE` (default `APP_RELEASE`).
- Only what Laravel reports (5xx and unexpected exceptions; 4xx problems are answers, not incidents).
- **Scrubbed:** no request body, headers, cookies, query string or IP; the user is an id; exception messages go through
  the same masking; stack frames carry file, line and function only (no arguments or variables). Tags: `request_id`,
  `workspace_id`, `trace_id`, so an event leads to its log lines and trace.
- **Rate limited:** 5 events a minute per error (class, file and line) and 60 a minute in all
  (`SENTRY_PER_ERROR_PER_MINUTE`, `SENTRY_PER_MINUTE`): one job failing millions of times (the #478 incident) sends a
  handful. Sent after the response in a request, right away in a job; a tracker that is down only loses its events.

## Turning it on (owner steps)

1. Pick the error tracker (Sentry's free tier, or a self-hosted GlitchTip) and create a project: put its DSN in the vault
   (`sentry_dsn`).
2. For traces, add a collector (a compose service; config in `infra/` in its own PR), and set
   `otel_exporter_otlp_endpoint` (e.g. `http://otel-collector:4318`) and, if the backend needs one,
   `otel_exporter_otlp_headers`.
3. Ansible `--tags app`. Check: trigger an error on a Lab workspace, see it in the tracker with its `request_id`; see a
   request's trace in the backend.
