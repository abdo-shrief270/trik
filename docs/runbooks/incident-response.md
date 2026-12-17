# Incident response

For anything that hurts sellers now: the app or the API down or slow, messages not arriving or not sending, orders not
syncing, data shown to the wrong workspace, a leaked secret. Specific playbooks: [`queue-backlog.md`](queue-backlog.md),
[`webhook-outage.md`](webhook-outage.md), [`dispatcher-rate-limited.md`](dispatcher-rate-limited.md),
[`courier-api-down.md`](courier-api-down.md), [`database-failover.md`](database-failover.md),
[`failed-jobs-alert.md`](failed-jobs-alert.md), [`ops-alerts.md`](ops-alerts.md), [`app-key-rotation.md`](app-key-rotation.md).

## Severity

| Level | Means | Examples | Tell sellers |
|---|---|---|---|
| **S1** | Everyone, or any data exposure | API down, inbound messages lost, a cross-workspace read, a secret leaked | Incident announcement + status page within 15 minutes |
| **S2** | One core flow broken or badly slow | sends failing for many numbers, a store connector down for everyone | Incident announcement if it lasts over 30 minutes |
| **S3** | A few workspaces, or a workaround exists | one number throttled, one store's webhooks failing | Tell the workspace through the help desk |

## The first 15 minutes

1. **Start the notes**: copy [`incident-template.md`](incident-template.md) to `docs/incidents/<date>-<title>.md` (or a
   private note while it may hold personal data), write the time and what you see. Times in Africa/Cairo.
2. **Look**: Trik HQ → Health (queues, scheduler, webhook backlog, failed jobs, Redis), `/v1/status`, the error tracker
   when `SENTRY_DSN` is set, and the logs:
   ```bash
   cd /srv/trik/infra/production
   docker compose ps                                     # anything restarting or unhealthy?
   docker compose logs --since 15m api worker scheduler | tail -200
   ```
   Logs are JSON when `LOG_FORMAT=json` (one object per line): `request_id` (the `X-Request-Id` a seller's error shows),
   `workspace_id` and `trace_id` join a request, its jobs and its error report ([`observability.md`](observability.md)).
3. **Decide the level** (above) and tell sellers for S1/S2: **Trik HQ → Announcements → New**, kind *Incident* (sellers
   can't dismiss it), Arabic and English; **Trik HQ → Status page** for status.trikhq.cloud.
4. **Stop the bleeding before the root cause**: roll back ([`rollback.md`](rollback.md)), turn a feature off, pause a
   workspace (HQ → suspend), or turn on read-only **maintenance mode** (HQ → Operations; webhooks keep being stored, so
   no inbound message is lost). Prefer what can be undone.
5. **Don't destroy evidence**: no `FLUSHALL`, no deleting `failed_jobs`, no dropping tables. Destructive steps are 🔒 Abdo.

## Data exposure or a leaked secret (always S1)

- A secret in git, a log, a screenshot: rotate it at once ([`secret-rotation.md`](secret-rotation.md)); a committed
  secret is rotated, never allow-listed. Then look for use (provider dashboards, `platform_audit_events`).
- A workspace saw another's data: suspend the affected access path (turn the feature off or roll back), keep the request
  ids, and find every affected request in the logs before closing. Personal-data notification duties are Abdo's
  decision (🔒).

## Closing

1. Confirm it's fixed the way the playbook says (queues drained, alert closed, the seller's flow works on a Lab
   workspace).
2. End the announcement and the status page incident.
3. Within two days: finish the notes (timeline, root cause, what changed) and open issues for every follow-up. Blameless:
   what let it happen, not who.
