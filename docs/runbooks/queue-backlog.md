# Queue backlog

Jobs wait longer than they should: replies go out late, orders sync late, webhooks pile up behind them. The alert is
`queue.lag.<queue>` ([`ops-alerts.md`](ops-alerts.md)); this is the longer version.

**Queues:** `default` (everything sellers wait for: sends, webhook drains, store syncs, notifications; the `worker`
service, `WORKER_REPLICAS` containers, 2 by default), `long` (imports, exports and other jobs that take minutes; the same workers) and `lab`
(System Lab only; `lab-worker`). All live in the
`redis-queue` instance (persisted, never evicts). Jobs waiting behind another one of the same customer (`turns:*` keys there, `App\Support\Queue\Turns`) are
not in the queue's depth; they come back by themselves, a reply after 10 minutes at most. Failed jobs go to `failed_jobs` on the catalog.

## How you notice

- The `queue.lag.default` alert (email, HQ banner) or the failed-jobs alert at the same time.
- HQ → Health → Queues: depth and the oldest job's age.
- Sellers: "my reply shows as pending", "orders came late".

## How bad

| Oldest job | Effect |
|---|---|
| under 1 minute | normal under a backfill |
| 1 to 10 minutes | replies and confirmations late; S2 if it keeps growing |
| over 10 minutes | customers see silence; WhatsApp's 24-hour window can close on late replies; S1 |

## Steps (server, `/srv/trik/infra/production`)

1. **Are workers running?** `docker compose ps worker` (2 healthy), `docker compose logs --since 10m worker | tail -100`.
   A worker restarting in a loop (memory, a fatal error) shows here. Restart: `docker compose up -d worker`.
2. **Is it a burst?** A store backfill adds thousands of jobs. Watch the oldest age for 5 minutes: if it falls, wait. Campaigns are not
   the cause: they have queues of their own (`campaigns:*`, one row in HQ), which the same workers serve when `default` is empty, and make
   way within a second (`App\Support\Queue\CampaignQueue`). Nor are imports and exports that take minutes: they wait in `long`, and at most half
   of the workers have one (`App\Support\Queue\LongQueue`). More workers run more of them beside each other.
3. **Is one job type failing and retrying?** HQ → Health → Failed jobs, by class. A job that throws on every attempt
   keeps its retries in the queue: fix or roll back the release ([`rollback.md`](rollback.md)), and see
   [`failed-jobs-alert.md`](failed-jobs-alert.md). Remember #478: a job queued without its workspace fails forever.
4. **Is one workspace flooding it?** The logs' `workspace_id` on the job lines (and HQ → Health → Webhook backlog for
   webhook drains). A store or number in
   a loop: pause it from HQ (suspend the workspace, or disconnect the store) and tell the seller.
5. **Is Redis healthy?** HQ → Health → Redis (`redis.memory.queue` alert). The queue instance never evicts: when full it
   refuses writes, and new jobs fail to queue. Free memory by draining, never by `FLUSH*` (🔒 Abdo, and it loses jobs).
6. **More workers**, when the server has room (`docker stats`, `free -m`): raise `WORKER_REPLICAS` in
   `infra/ansible/templates/env.j2` (a PR), then Ansible `--tags app`. Each worker uses up to 256 MB and one database
   connection; the API's connection budget is in [`database-roles.md`](database-roles.md).

## Confirm it's fixed

The oldest job's age back under a minute in HQ → Health, the alert closed (it closes by itself under its recovery
line), and a test message from a Lab number goes out and comes back within seconds.

## Afterwards

Write the incident notes; if a job type caused it, open an issue for a test that would have caught it (tenancy in the
payload, idempotency, retries with backoff).
