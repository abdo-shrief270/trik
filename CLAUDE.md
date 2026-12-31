# CLAUDE.md — working on Trik

Trik (trik.chat) is a WhatsApp-first commerce SaaS for e-commerce sellers (Egypt and MENA first, then more
countries): a shared inbox, COD order confirmation over WhatsApp, refusal risk, store connectors (Shopify,
EasyOrders), campaigns, automations and billing. Owner: Abdo (abdo-shrief270), backend developer, Cairo. He writes
in English or Arabic; answer in English unless he writes Arabic. He prefers complete, polished PRs over small partial
ones, and expects security, load and edge cases checked before he merges.

## Read first

| What | Where |
|---|---|
| Product plan, milestones, every feature as an issue | `docs/plan/PLAN.md` (GitHub issues are generated from it) |
| Architecture decisions | `docs/architecture/adr/` (0009 BSP first, 0010 scale path, 0011 Hostinger first, 0012 organizations, 0013 HQ, 0014 System Lab, 0015 replicas and shards) |
| Runbooks (deploy, releasing a feature, backups, failover, edge, shared host) | `docs/runbooks/` |
| Release notes with the owner's steps | `docs/releases/` |
| User guides (sellers, HQ handbook): change them with the screen | `docs/guides/README.md` |
| The UI: foundation, kit, visual checks | `docs/frontend/` |
| Security review and its fixes | `docs/security/2026-11-review.md` |
| HTTP API contract (source of truth) | `packages/contracts/openapi/trik.v1.yaml` |
| Event contracts | `packages/contracts/events/*.schema.json` |
| Each backend module | `apps/api/modules/<Name>/README.md` |
| The agent team, dispatch table and hand-off format | `docs/agents/README.md` (agents in `.claude/agents/`) |

## Stack

- **API** (`apps/api`): Laravel 13 on PHP 8.5, Octane (FrankenPHP in prod, Swoole locally/CI), Sanctum, Pest,
  Larastan level 8, Pint. PostgreSQL 19, Redis 8 (queues and cache), Centrifugo v6 (real time).
- **Seller app** (`apps/web`, app.trik.chat) and **Trik HQ** (`apps/admin`, trikhq.cloud, behind Cloudflare Access and
  staff two-step sign-in): Nuxt 4, client-only. **Landing** (`apps/landing`, trik.chat): static Nuxt 4 + GSAP/Lenis,
  Arabic at `/`, English at `/en`.
- **Mobile** (`apps/mobile`): Flutter, a folder skeleton only so far (`make scaffold-mobile` creates the app; Drift for
  offline). **Go services** (`services/`, ADR 0017) for receiving WhatsApp and sending campaigns, off by default; `services/status-worker` is the Cloudflare Worker for
  status.trikhq.cloud.
- **Infra** (`infra/`): Ansible (`infra/ansible`), the production compose and `deploy.sh` (`infra/production`), the edge
  Caddyfile (`infra/edge`), local replica/HA stacks (`infra/docker`). Runbooks are in `docs/runbooks/`.
- **Hosting:** Hostinger VPS first, AWS later (ADR 0011). WhatsApp through a BSP (360dialog) first (ADR 0009); Trik's
  own Meta app (Tech Provider) later.

## Non-negotiables (every person and agent)

- GitHub is the source of truth. Branch and PR only; never push to `main`. The repository is **public**: never commit
  secrets, server IPs, personal emails or private data.
- CI stays green and no check is ever removed or skipped: Pint, PHPStan 8, Pest, the Octane probes, the replica and
  two-shard jobs, web/admin/landing/mobile/services/status-worker builds, gitleaks, composer/pnpm audit, govulncheck,
  Database HA (on infra changes).
- Production runs **one** database. The replica, shard and HA code (ADR 0015) must keep working in CI, but is not
  turned on in production without Abdo's approval.
- Every query and job is workspace-scoped and shard-aware. A job without its workspace is a bug (the 4.8 M
  `failed_jobs` incident, fixed in #478).
- Never create accounts or data in production. Test with local builds and the System Lab (lab workspaces never call
  WhatsApp, Shopify or EasyOrders). There is no staging environment yet.
- Production changes only through: GitHub release → Deploy workflow → `infra/production/deploy.sh`. Server config only
  through `infra/ansible`. No ad-hoc changes over SSH.
- The VPS also hosts another product (`/srv/dentlegal`). Never touch it.
- All UI text goes through i18n keys. Arabic (RTL) is the default, English (LTR) second; check every UI change in both.
- Brand rules (every app): numbers in Western digits in both languages (format with `ar-EG-u-nu-latn`, never plain
  `ar-EG`); lime only means "confirmed": the third tick of the mark and the "Trik'd" chip (ink text), nothing else.
- UI work builds on the foundation: tokens in light and dark, the kit, the shell (`UiFrame`), motion and feature
  states are in `docs/frontend/ui-foundation.md`. No hex colours or one-off sizes in pages.
- Follow existing conventions; read the relevant ADRs before designing anything.

## Always ask Abdo first (🔒)

Production releases and migrations; anything destructive (data, queues, branches, DNS, Cloudflare Access); spending
money; app-store or Meta submissions; sending messages or emails for him; changes of scope or dates; merging a PR.

## Workflow (ClickUp board + agent team)

ClickUp (space "Trik") is the board. Columns: PLANNING → UI → ARCHITECTURE → SYSTEM DESIGN → IMPLEMENT → SECURITY →
CODE REVIEW → TESTING → DONE (+ BLOCKED). The main session is the orchestrator: it spawns the agents in
`.claude/agents/` (subagents cannot spawn subagents) using the dispatch table in `docs/agents/README.md`.
Agents never move tasks between columns. When finished: tick their subtasks, post the hand-off comment, add the tag
`ready-for-next`. A problem from an earlier stage → tag `needs-rework` + a comment saying what and why.

## Backend architecture (apps/api)

- **Modular monolith:** `modules/<Name>/src/{Domain,Application,Infrastructure,Http}`, plus `database/migrations`,
  `tests/{Unit,Feature}` and a README. `Modules\<Name>\<Name>ServiceProvider` (extends `ModuleServiceProvider`)
  is found automatically and loads migrations, `src/Http/routes.php` under `/v1`, and `src/Http/webhooks.php`
  under `/webhooks`. Create one with `scripts/new-module.sh <Name>`. Keep empty folders with a `.gitkeep`:
  the layout test needs them.
- **Module boundaries (architecture tests enforce them):**
  - `Domain` has no framework code.
  - A module never uses another module's `Infrastructure` (models). Cross-module access goes through the other
    module's `Application` classes (readers, presenters, DTOs) or `app/Support` contracts.
- **Tenancy (never weaken):**
  - The app connects as the restricted role `trik_app` (`server_options` role). Every tenant table has
    `workspace_id` and `RowLevelSecurity::enable()`: reads match `app.workspace_ids`, writes match `app.workspace_id`.
  - Models use `BelongsToWorkspace`. `TenantContext::run($ws, fn)` for one workspace; `runReadOnly([...])` across
    the user's workspaces (organization views, badges).
  - Jobs carry the workspace (`QueueTenancy`). Cross-workspace system work uses the `owner` connection (ids only),
    then runs each item inside its workspace.
  - Webhook routing uses narrow `SECURITY DEFINER` functions.
- **Read replicas (ADR 0015):** `DB_READ_HOST` sends plain selects to synchronous (`remote_apply`) replicas, so a
  replica read never misses a committed write. `TrikPostgresConnection` keeps writes and locks on the primary even
  through `select()`, and the tenant settings reach the read connection (`ReadConnectionEstablished`). Never set up an
  asynchronous replica as a read host. Run `make replica-up` then `make replica-test` to test against a real one.
  The production layout (Patroni, etcd, HAProxy, our read check) is `infra/docker/ha`: `make ha-up`, `make ha-test`,
  `make ha-drill` (0 lost commits, 0 stale reads; runbook `docs/runbooks/database-failover.md`).
- **Shards (ADR 0015):** every table has a home in `config/shards.php`: the **catalog** (users, workspaces, members,
  roles, HQ…) or the workspace's **shard** (contacts, orders, inbox, WhatsApp, commerce…). A new table must be listed
  there (`ShardHomesTest`).
  - Activating a workspace makes its shard the default connection. Catalog models `use OnCatalog`.
  - Query-builder code on catalog tables uses `Catalog::table()`, `Catalog::transaction()`, `Catalog::afterCommit()`
    (`DB::table()` follows the workspace to its shard; `ShardHomesTest` rejects `DB::table('<catalog table>')`).
  - Writes to `workspaces` / `workspaces_organizations` call `ShardMirror` (each shard keeps copies of its rows).
  - Shard tables reference only shard tables and those copies: never `users` or another catalog table.
  - Before a workspace is known (webhooks, privacy requests): `ShardRouter` asks each shard's definer function.
  - System work across workspaces loops over `Shards::shardOwners()`; HQ functions run on the workspace's shard
    (`ShardDirectory::connection()`) or on every shard, merged.
  - No transaction spans two databases. Migrations: `php artisan trik:migrate` (every database).
  - Tests: `useSecondShard()` / `shardOf($ws)` (tests/Helpers.php). CI's `shards` job runs everything with two shards;
    locally: `make shards-test` (needs `make replica-up`).
- **API conventions:**
  - Errors are RFC 9457 problem+json via `App\Support\Http\Problem` (stable `code`). 4xx problems are not logged.
  - Lists use cursor pagination (`CursorPage`, with validated cursors).
  - Writes that send or create take `idempotency:required`.
  - **Change `trik.v1.yaml` first.** `OpenApiCoverageTest` fails if a route or its `can:` permission is missing.
    Edit the YAML with a PyYAML load/dump script (no-alias dumper, keep the first comment line), then validate
    with `openapi-spec-validator` (or `npx --yes @redocly/cli lint packages/contracts/openapi/trik.v1.yaml`; neither is installed by the apps); dump with `width=float("inf")` so the round trip is byte-identical. Regenerate the client types (`pnpm api:types` in
    `apps/web` and `apps/admin`) in the same PR: CI compares them with the contract.
- **Permissions:**
  - Each module declares `permissions()`; routes use `can:<module>.<thing>.<action>`.
  - Built-in roles are in `Modules\Workspaces\Domain\WorkspaceRole` (update the agent list and `PermissionsTest`
    when adding permissions).
  - Grant ceiling: nobody grants more than they have.
  - Organization permissions are a separate catalogue (`X-Organization-Id`).
- **Events:**
  - Publish after the commit (`DB::afterCommit()`), with **one exception**: what a WhatsApp batch sets off (`MessageReceived`, `MessageStatusChanged`,
    `TemplatesApproved`, Inbox's `CustomersWrote`) is published at the end of the batch's own transaction (`App\Support\Queue\BatchJobs`,
    `WhatsApp\Application\Reactions`), and the jobs are stored with it, so a killed worker loses none. Messenger, Instagram and the website chat the same (`AssignedCustomersWrote`, `StoredJobs::with()`). Their listeners therefore only queue jobs and
    write rows on the workspace's shard: no HTTP call, no mail, no live update outside `DB::afterCommit()`, nothing a rollback can't undo, and
    no `ShouldBeUnique` job unless something else queues it again (a killed worker leaves its lock). With `sync` (tests) they run after the commit.
  - A job that a stored row needs (a message to send) goes with `App\Support\Queue\StoredJobs::dispatch()` in the row's transaction, not `dispatch()->afterCommit()`: a process killed right after the commit loses that. The
    job must not be unique, looks at the state it finds, and decides itself when it is too late.
  - Events with a contract (`packages/contracts/events`) implement
    `OutboxEvent` and are also written with `Outbox::record()` **inside** the change's transaction (#29; the `outbox`
    flag; `docs/runbooks/outbox.md`); a new contract needs a producer in `EventContractsTest`.
  - In-transaction, set-based listeners are allowed only where documented (e.g. `WhatsApp\MessagesLogged` → inbox).
  - Real time goes through `App\Support\Realtime\Realtime` (Centrifugo, best effort, after commit): `inbox:{workspace}`
    and `user:{id}` channels. "This area changed, read it again" is `App\Support\Realtime\Live`: every write to a table of `config/live.php` tells its area after
    the commit by itself (a new table must be listed there), a burst is two messages. The screen: `LIVE_DATA` for `useAsyncData`,
    `useLive('area', refresh)` for the rest; no timers or channels beside it (`docs/architecture/notes/2026-12-live-updates.md`).
- **Feature flags:** `feature:<name>` middleware, config `trik.features.*` (`all` | `none` | workspace ids). v2: one
  resolver (`App\Support\Features\Features::decide()`: emergency off, override, lab, the feature's rule from HQ, config)
  with dates evaluated when read; a feature without a rule behaves exactly as before (Platform README).
- **Observability (#31):** logs carry `request_id` (Laravel `Context`, also in the jobs a request queues),
  `workspace_id` and `trace_id`, and mask emails, phones and secret-looking keys (`App\Support\Observability`); never
  put personal data in exception messages. Traces (`OTEL_EXPORTER_OTLP_ENDPOINT`) and the Sentry-compatible error
  tracker (`SENTRY_DSN`) are off until set (`docs/runbooks/observability.md`).
- **Encrypted columns (#362):** a new `encrypted*` cast goes in `App\Support\Encryption\EncryptedColumns` and its model
  uses `EncryptedAtRest` (`EncryptedColumnsTest`). After an APP_KEY rotation, `php artisan trik:keys:reencrypt` rewrites
  them with the new key (runbook `docs/runbooks/app-key-rotation.md`). A value no key reads throws `UnreadableSecret`:
  fail closed for that record (webhook 401, job fails once, API 409 `secret-unreadable`), never a 500 loop.

## Pitfalls already hit (don't reintroduce)

- **Octane:** a runtime callback (`Gate::before`, rate limiters…) must resolve services with `app()`, never a
  provider's `$this->app` (it is the boot container: per-request scoped state is invisible). An arch test and the
  CI Octane probe step guard this.
- **Time zones:** both DB connections set `'timezone' => 'UTC'`. Laravel writes timestamps without an offset; a
  non-UTC session shifts them. CI's Postgres is UTC and won't show it.
- **jsonb** returns keys in its own order: compare decoded arrays as values (`==`), not as JSON strings or `===`.
- **Generated columns** (e.g. `orders_orders.stage`) are stale on a saved model: compute in PHP with the same rule
  (`BoardStage::of`) and keep a test that both agree.
- **A killed worker's job runs again** after its own time (`$timeout`, else 60 s) and 5 seconds, not after an hour (`RecoveringRedisQueue`): a job reads the
  state it finds, and a lock or claim it leaves must end by then or be its own to take back. A new scheduled command gets its time in `Support\Scheduling\Overlap`.
- **What runs for every message goes through `App\Support\Database\Kept`:** a fixed text (lists as one array or JSON value, columns by name), so PostgreSQL plans it once and not for each batch: planning was two
  thirds of its work. A listener of a webhook batch looks whether it has anything to do before it is built. `BatchProcessingTest` counts the statements: don't raise its number, find another place.
- **A job that may take minutes** goes to `LongQueue::name()` (at most half of the workers have one): on `default`, two of them stop every message, order and live update.
- **Mail and other slow I/O never run inside a request:** notifications are queued (`afterCommit`).
- **Operational alerts never use the queue:** `platform:watch` sends them synchronously from the scheduler, and
  `PLATFORM_ALERT_URL` is an external dead man's switch (the one exception to "notifications are queued").
- `failed_jobs` (on the catalog) can hold millions of rows: never `count(*)` or scan it without a `failed_at` bound, and
  never cast its payload to `jsonb`/`json` (a serialized private property is `\u0000`, which Postgres refuses; read
  fields from the text, `FailedJobs::JOB_SQL`).
- `migrate:fresh` does not drop functions: use `create or replace function` in migrations.
- Laravel test client keeps the first authenticated user: call `app('auth')->forgetGuards()` before switching
  users (`inboxAs()` in `tests/Helpers.php` does this). Shared test helpers live in `tests/Helpers.php`.
- A second DB connection in a test can't see the test's uncommitted data (and can deadlock on it).
- **Cached security state** (suspension, features, maintenance, limits) goes through `App\Support\Cache\Generational`
  (`remember()`, `invalidate()` in the write's transaction), never `Cache::remember` + `Cache::forget`: a read in flight
  puts the old value back after the forget. With Redis down it reads the database, never a default
  (`docs/architecture/notes/2026-12-cache-generations.md`; an architecture test guards it).
- `failed_jobs` lives on the catalog (the queue failer writes to the `pgsql` connection, whichever shard the job ran on)
  and can hold millions of rows: never `count(*)` or scan its payloads without a time bound (a full `group by` ran for
  minutes in production). Use `failed_at` ranges and `pg_class` estimates.
- The scheduler runs in its own container (`schedule:work`, the owner environment), separate from the queue workers.

## Running things

```bash
# services (local or cloud workspace): PostgreSQL 19 + Redis 8
#   docker compose up -d postgres redis   (or a local cluster; this repo's past sessions used port 5433)
cd apps/api
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate --database=owner            # migrations always on the owner connection
vendor/bin/pint && vendor/bin/phpstan analyse --no-progress && vendor/bin/pest
# security probes against the app under Octane (CI runs these too):
php artisan octane:start --server=swoole --port=8099 &
python3 ../../tests/security/api_probe.py http://127.0.0.1:8099 --db "host=127.0.0.1 port=5432 user=trik password=trik dbname=<db>"
```

Before every PR: Pint, PHPStan (level 8, no ignores), the full Pest suite, a valid OpenAPI file, and the probe
script under Octane. CI also runs **Security** on every PR: gitleaks over the whole history (`.gitleaks.toml` allow-lists
fixture passwords in tests, for the generic rule only), `composer audit`, `pnpm audit` (high and critical fail) and
`govulncheck`. A committed secret is rotated, never allow-listed. Add probes for every new endpoint (IDOR from another workspace, permission escalation,
forged fields). Measure hot paths when you touch them (the webhook drain was ~3,000 deliveries/s per worker).

## Git and PRs

- Branch from `main` (or stack on the open PR it depends on, and say so in the PR). Never push to `main`.
- Delete `dump.rdb` and `apps/api/dump.rdb` before committing (Redis writes them; they are git-ignored, but check).
- GitHub CLI: use `gh api` REST calls only (GraphQL is blocked in Claude sessions). Open PRs with
  `gh api repos/abdo-shrief270/trik/pulls -f title=… -f head=… -f base=… -F body=@file`.
- PR body: what it adds, bugs found, checks run; "API part of #N" when web/mobile tasks of the issue remain, "Closes #N"
  only when the issue is fully done. Comment on the issue with what landed.
- Wait for CI (`gh api repos/…/commits/<sha>/check-runs`) and fix failures before reporting done.

## Where things stand (update this section when it changes)

Done and merged on `main`:
- foundation (#24–#30);
- the WhatsApp provider layer (360dialog / Meta Cloud / Fake, partitioned storage, batch webhook drain);
- permissions and roles;
- ADRs 0010–0012 and the security review;
- organizations above workspaces (#366), and organization roles, people and audit logs (#367);
- the inbox, badges, Orders, the confirmation engine and the confirmation board APIs (#379–#383);
- the landing site, the production deploy, Shopify (app, privacy webhooks, write-back), EasyOrders, the risk score,
  the web app (inbox, board, orders, settings) and pilot results (#386, #388–#400, #402–#404).

**Live since 2026-11-28** (release v1.0.1): `trik.chat` (landing), `app.trik.chat` (web app), `api.trik.chat`, on one
Hostinger VPS behind Cloudflare (proxied, origin certificate, the firewall only lets Cloudflare reach 443). Sign-up
email goes through Resend. The repository is public for now (free Actions): never commit a secret (push protection is on).

**Shipping = publishing a GitHub release** `vX.Y.Z` on `main` (`.github/workflows/deploy.yml`); merging deploys
nothing. Pre-releases build only. Actions → Deploy → Run workflow → a release chooses what runs (rollback). Production
caches routes and config (`RouteCacheTest` guards duplicate route names). Migrations must keep the previous release
working. Server setup is Ansible (`infra/ansible`, run as `deploy`; passwords are off for everyone, root may sign in with a key only when `root_ssh_keys` lists one).
#387 (waitlist API) is closed: there is no waitlist.

v1.13.0 holds v1.12.0 (published 2026-12-26 from `cb6e743`; notes in `docs/releases/v1.12.0.md`): campaigns no longer hold up customers' messages and are never sent twice, and the prices are on the
website. It holds v1.11.0 (2026-12-25, from `d8abbf8`; notes in `docs/releases/v1.11.0.md`): Redpanda and the Go services (ADR 0017), off in
production (`go_services: false`) until the owner takes the steps of `docs/runbooks/go-services.md`; the load test (`docs/runbooks/load-test.md`) comes first. The edge is on
`172.30.0.250`. It holds v1.9.2 (the same day, from `c635db9`: a customer's messages, what they set off and the replies keep their order; prepared as v1.10.0, a number that is not
used; notes in `docs/releases/v1.9.2.md`), v1.9.1 (2026-12-24, from `85f9fba`: menus that opened under something else) and v1.9.0 (the same day, from `bc03987`; notes in
`docs/releases/v1.9.0.md`): Trik's pages inside Shopify and WordPress
(`store_pages`) and a seller's own Meta app (`own_meta_app`), both `none` in production, on top of v1.8.0 (the same day, from `5a46233`): the UI
refresh of every screen and email, feature flags v2, and the APIs behind the new screens (#603 to #637). Nearly every feature is off in
production; they are turned on in **HQ › Features**, not with `FEATURE_*` settings: `docs/runbooks/feature-rollout.md`.

**v1.14.0** (2026-12-27; notes in `docs/releases/v1.14.0.md`; v1.13.0 and v1.13.1 went live the same day): everything on the screen updates by itself, campaigns about six times as fast, long jobs in a
queue of their own (`long`), stored messages always sent or marked failed.

**v1.15.0 is live** (since 2026-12-28, from `06eea2fe`; notes in `docs/releases/v1.15.0.md`): filters that add up and saved views for the team, and about twice as many received messages a second.
**v1.16.0 is next** (not published; notes in `docs/releases/v1.16.0.md`): live updates that no longer stop for a minute, right numbers beside the filters, the screens for branches (off), and an edge that can stand behind a front door (off).

**The status page is live** (https://status.trikhq.cloud, since 2026-12-28; `services/status-worker`). Unlike the rest, it deploys itself: a merge to `main` that touches `services/status-worker/`,
`packages/design-tokens/` or its workflow puts the page live. Ask the owner before merging one.

**Measured on 2026-12-26** (8 CPUs, ADR 0017): about 2,300 events a second in comfort with the Go services, 5,000 at most; about 300 and 850 without them (since 2026-12-27 a message costs a third to half of that: on a 4-CPU runner the end went from about 280 to 750; not measured again on 8 CPUs). Nothing was lost or out of order in any run. The peak of 15,000 isn't proven.

**Not set up in production yet:** a way for sellers to connect a WhatsApp number (Trik's own Meta app #336, 360dialog, or `own_meta_app`: `docs/integrations/own-meta-app.md`), and online payment (#149): the
`billing` feature is off, and a payment made another way is entered in HQ › a workspace › Billing › Grant credit.

The Redis roles cutover is done (2026-12-24): production runs `redis-queue` and `redis-cache`; the tombstone key, the shared `app_private`
volume and two minutes for a worker to finish its job came with it. Owner steps still open: the cache split (`redis_cache_split: true`, step 7
of the cutover in `docs/runbooks/deploy.md`), encrypted sessions (`session_encrypt: true`, signs web users out once),
and the rest of the list in `docs/releases/v1.8.0.md`. Done on 2026-12-25: Ansible `--tags app` from v1.11.0's code (the edge's address, and the server's side of the pages inside
Shopify: `EMBED_DOMAIN` and `SHOPIFY_EMBEDDED_URL`), and customers' data kept out of the database's log (`docs/runbooks/database-roles.md`). Done on 2026-12-26: backups also go to Cloudflare R2, and a restore from there passed (`docs/runbooks/backups.md`). The pages inside Shopify still need the DNS record
`embed.trik.chat` and an app: its id and secret go into the vault (`SHOPIFY_EMBEDDED_APPS` is empty), then `--tags app` once more (`docs/integrations/shopify-pages.md`, "The owner's steps").

Not done: real payment gateways and couriers (#149, #202), an SMS provider (#198), showing the website chat inside a shop's site (the edge forbids
framing the app), the APP_KEY rotation itself, Meta templates for address requests, shipping and reviews.

Marketing site: `apps/landing` (static Nuxt, Arabic first, `/en`), see its README. Every call to action opens a WhatsApp
chat (`NUXT_PUBLIC_WHATSAPP_NUMBER`). `?r=reel1` names the reel a visitor came through; daily totals only, no cookie (`/v1/site/events`, HQ › Reels and posts):
keep it free of anything that needs a consent banner. No public email address yet. Keep the copy in
`apps/landing/i18n/locales/{ar,en}.json` in step, and keep the brand rules (lime only for "confirmed", never on light).

Runbook: `docs/runbooks/deploy.md` (server, Cloudflare, DNS, email, releases, rollback).

**Trik HQ** (trikhq.cloud, behind Cloudflare Access; ADR 0013, epic #414) is on `main`:
- **Accounts:** viewing and diagnostics; suspend and reactivate; account actions; workspace deletion (two staff, 24 h).
- **Operations:** the Health page (queues, scheduler, webhook backlog, failed jobs, replay); the Operations page
  (backups and releases, from `infra/production/status/*.json`, which the server's scripts write: the folder isn't in
  the repo); announcements and read-only maintenance mode.
- **Observability today:** HQ Health and Overview *show* queue depth, overdue scheduled tasks and failed-job counts
  (`Platform\Application\SystemHealth`, `Overview`, `FailedJobs`); `/v1/status` derives public component states from queue
  lag and recent failures (`StatusPage`). Staff are alerted by `platform:watch` (failed jobs, v1.5.0; queue lag, webhook backlog, a late scheduler, stale
  backups and Redis memory, #521: `docs/runbooks/ops-alerts.md`), by backup failures (`BACKUP_ALERT_URL`) and by deletion notices.
- **Support:** support access grants (the seller's consent, A3); internal notes; the help desk (`Support` module:
  in-app tickets, the desk queue and the seller panel).
- **Testing:** the System Lab (ADR 0014): synthetic webhooks into sandbox workspaces (`workspaces.sandbox`). Lab numbers
  and stores never call WhatsApp, Shopify or EasyOrders: keep that fence when touching any outbound client.

**The public status page:** `GET /v1/status` (component states, lab excluded; incidents in HQ), and
`services/status-worker` (a Cloudflare Worker on status.trikhq.cloud). The Worker deploys once
`STATUS_WORKER_ENABLED`, `STATUS_D1_ID` and the `status` environment secrets are set (see its README).

**Failed jobs alert (#500) and Admin CI (#501):** `platform:watch` runs every minute and keeps `platform_alerts`; it
emails owner staff and pings a healthchecks.io URL (`platform_alert_url`); HQ Health shows the banner. Rate 25 in
5 minutes, total 100,000 rows, a 1 hour hold. Runbook `docs/runbooks/failed-jobs-alert.md`. Before v1.5.0, clear
`failed_jobs` (owner). `apps/admin` and `apps/web` must keep the same nuxt, vue, vue-router and vue-tsc (CI guard;
Dependabot bumps both together).

**Still open:**
- support sessions and impersonation (A4), after a penetration test;
- the desk's WhatsApp channel (Trik's support number) and its later phases (D3–D6);
- the legal review of privacy and terms 1.1 (#430).

**Release v1.4.0** (2026-12-13) ships the fix for the failed-jobs flood (#478), the security updates (#493), the HQ
workspace page fix (#492) and the small fixes (#498). Database HA (`infra/docker/ha`, #485) is in the repo, not in
production. The status Worker still needs credentials from Abdo.

Next: pilot installs (#335) once the Shopify app exists; infra (#346, #350, #352, #360–#362, mostly needs the server);
the mobile app. (The real-time token endpoint, `POST /v1/realtime/token`, and team invitations already exist.)
