# Runbooks

One file per scenario. Each runbook says: how you notice, how bad it is, what to do step by step, how to confirm it is fixed.

- [`deploy.md`](deploy.md): first production setup, releases, rollback
- [`edge-proxy.md`](edge-proxy.md): client IPs and trusted proxies behind Cloudflare
- [`database-roles.md`](database-roles.md): the three PostgreSQL roles and where each is used
- [`database-failover.md`](database-failover.md): Patroni, HAProxy and etcd; guarantees, failover drills, step 4 rollout
- [`app-key-rotation.md`](app-key-rotation.md): APP_KEY escrow, rotation, re-encryption, rollback, a suspected leak
- [`failed-jobs-alert.md`](failed-jobs-alert.md): the failed jobs alert in HQ and by email, the first 10 minutes, healthchecks.io
- [`ops-alerts.md`](ops-alerts.md): the other operational alerts (queue lag, webhook backlog, late scheduled tasks, backups, Redis memory): what each means, first checks, silencing and clearing
- [`admin.md`](admin.md): platform staff, the admin area, access reviews
- [`two-factor-reset.md`](two-factor-reset.md): turning off someone's two-step sign-in from Trik HQ (identity checks first)

Planned:
- `meta-webhook-backlog.md`: inbound webhooks piling up in Redpanda
- `dispatcher-rate-limited.md`: Meta throttling a number or the account
- `courier-api-down.md`
- `incident-template.md`
