# Runbooks

One file per scenario. Each runbook says: how you notice, how bad it is, what to do step by step, how to confirm it is fixed.

- [`deploy.md`](deploy.md): first production setup, releases, rollback
- [`rollback.md`](rollback.md): undoing a feature, a release, a server setting or data, fastest first
- [`feature-rollout.md`](feature-rollout.md): releasing a feature from HQ (pilot, plan, steps, dates, emergency off) and what a seller sees
- [`incident-response.md`](incident-response.md): severity, the first 15 minutes, telling sellers, data exposure, closing
- [`incident-template.md`](incident-template.md): the notes every incident keeps
- [`queue-backlog.md`](queue-backlog.md): jobs waiting too long (workers, bursts, a failing job type, one workspace, Redis)
- [`webhook-outage.md`](webhook-outage.md): nothing arrives from WhatsApp or a store, or deliveries pile up unprocessed
- [`dispatcher-rate-limited.md`](dispatcher-rate-limited.md): WhatsApp throttling a number or the account
- [`courier-api-down.md`](courier-api-down.md): a courier's booking API or tracking webhooks down (real couriers: #202)
- [`backups.md`](backups.md): backups on and off the server, restore (point in time, new server), drills
- [`database-failover.md`](database-failover.md): Patroni, HAProxy and etcd; guarantees, failover drills, step 4 rollout
- [`shard-add.md`](shard-add.md): adding a database shard (ADR 0015)
- [`database-roles.md`](database-roles.md): the PostgreSQL roles, where each is used, and the Go services' two
- [`app-key-rotation.md`](app-key-rotation.md): APP_KEY escrow, rotation, re-encryption, rollback, a suspected leak
- [`secret-rotation.md`](secret-rotation.md): every other secret: where it lives, how to rotate it, who notices
- [`bot-check.md`](bot-check.md): Cloudflare Turnstile on sign-up and password reset: turning it on in two steps, off again, what people see
- [`edge-proxy.md`](edge-proxy.md): client IPs and trusted proxies behind Cloudflare
- [`failed-jobs-alert.md`](failed-jobs-alert.md): the failed jobs alert in HQ and by email, the first 10 minutes, healthchecks.io
- [`ops-alerts.md`](ops-alerts.md): the other operational alerts (queue lag, webhook backlog, late scheduled tasks, backups, Redis memory): what each means, first checks, silencing and clearing
- [`observability.md`](observability.md): structured logs with correlation ids and masking, traces (OpenTelemetry), error tracking
- [`go-services.md`](go-services.md): Redpanda and the Go services: turning them on step by step, the way back, alerts, a full or lost disk, privacy
- [`load-test.md`](load-test.md): the load test on rented servers: what to rent, what to type, reading the table, deleting it
- [`dispatcher.md`](dispatcher.md): campaigns sent by the Go dispatcher: on, off, what to look at
- [`outbox.md`](outbox.md): the transactional outbox, its relay and transports (log today, Redpanda later)
- [`wordpress-plugin.md`](wordpress-plugin.md): the WooCommerce plugin: how sellers get it, their problems, a leaked key, WordPress.org later
- [`admin.md`](admin.md): platform staff, the admin area, access reviews
- [`two-factor-reset.md`](two-factor-reset.md): turning off someone's two-step sign-in from Trik HQ (identity checks first)
- [`shared-host.md`](shared-host.md): the other product on the same server
