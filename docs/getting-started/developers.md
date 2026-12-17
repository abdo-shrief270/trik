# Developer getting started

From a clean machine to a running Trik with realistic data in about 15 minutes. This page is for the people who build
and run Trik; sellers and sales read [`tour.md`](tour.md) and the [user guides](../guides).

## 1. Prerequisites

| Tool | Version | Used for |
|---|---|---|
| PHP | 8.5 | `apps/api` |
| PHP extensions | `pdo_pgsql`, `redis` (phpredis: `REDIS_CLIENT=phpredis`), `mbstring`, `intl`, `bcmath`, `sodium`, `openssl`, `curl`, `pcntl`, `zip`, `xml`, `dom`, `fileinfo` | Laravel, Octane, encryption (libsodium), queues |
| Composer | 2.x | PHP dependencies |
| Node.js | 26 | `apps/web`, `apps/admin`, `apps/landing` |
| pnpm | 12 (`packageManager` in each app's `package.json`; `corepack enable`) | web dependencies |
| Docker | with Compose v2 | the local stack: PostgreSQL, Redis, Mailpit, Centrifugo, Redpanda… |
| Python 3 + PyYAML (`pip install pyyaml`) | 3.11+ | the OpenAPI checks and the security probe (`tests/security/api_probe.py`) |
| GNU Make | any | the `make` shortcuts |

`./scripts/bootstrap.sh` checks most of this (Windows: `scripts\bootstrap.ps1`). Go and Flutter are only needed for
`services/` and `apps/mobile`, which this page does not cover.

## 2. Start the stack

```bash
cp .env.example .env     # local-only passwords and ports (never reuse them anywhere else)
make up                  # PostgreSQL, PgBouncer, Redis (queue and cache), Mailpit, Centrifugo, MinIO, Redpanda, ClickHouse, Meilisearch
make ps                  # wait until everything is healthy
```

PostgreSQL listens on `localhost:5432` (`POSTGRES_PORT` in `.env` changes it) and Redis on `6379` (queue) and `6380`
(cache). Mail never leaves your machine: open Mailpit at http://localhost:8025 to read it.

## 3. Set up the API

```bash
cd apps/api
cp .env.example .env
composer install
php artisan key:generate
php artisan trik:migrate        # migrates the catalog and every shard, as the table owner
```

Use `trik:migrate`, not `php artisan migrate`: it knows about shards (ADR 0015) and runs as the owner role while the app
runs as the restricted `trik_app` role (row-level security). `.env.example` already points at the local stack; set
`DB_PORT` there if you changed `POSTGRES_PORT`.

For the admin app (next section) allow its origin in `apps/api/.env`:

```
CORS_ALLOWED_ORIGINS=http://localhost:3000,http://localhost:3200
```

## 4. Load the demo data

```bash
make demo                            # from the repository root; = php artisan trik:demo (alias: trik:seed-demo)
make demo args=--with-hq             # also an HQ owner account (for the HQ part of the tour)
make demo args="--fresh --with-hq"   # delete the demo data (only that) and create it again, with new logins
```

It creates a demo organisation, **Trik Demo**, with two workspaces:

| Workspace | Language | Orders | What it shows |
|---|---|---|---|
| ليلى للأزياء, Layla Fashion | Arabic-first fashion store | 90 | RTL screens, Arabic names and addresses |
| Nile Electronics | English electronics store | 60 | LTR screens, English templates |

in every confirmation state (new, awaiting the customer, needs a call, confirmed, shipped, delivered, returned,
cancelled) and every risk level, with Egyptian names, governorates and districts from the Addresses dataset, and some
low-confidence addresses that need a fix. Each workspace also has a connected store, a WhatsApp number, approved
templates, about 40 to 60 inbox conversations, consents (with a few STOP requests), a draft and a completed campaign
with delivery results (on the **Campaigns** screens), and the data behind **Results**. There is one support ticket and,
with `--with-hq`, one HQ staff account.

**Logins.** There is no fixed demo password: the command makes one for each run and **prints it once**, at the end,
with the accounts (copy it then; it is stored only as a hash). One password for all of them:

| App | Email | Role |
|---|---|---|
| Seller app | `owner@demo.trik.test` | owner of both workspaces |
| Seller app | `admin@demo.trik.test` | admin |
| Seller app | `agent@demo.trik.test` | agent |
| HQ (only with `--with-hq`) | `hq@demo.trik.test` | HQ owner |

HQ also needs a two-step code: the command prints a random authenticator secret (add it to any authenticator app) and a
code that is valid right now. To choose the password yourself (for a sales script), pass
`--password=<12 characters or more>`; it ends up in your shell history, so use one you don't use anywhere else. Lost the
password? `make demo args="--fresh --with-hq"` recreates the demo with new logins. Why random: the repository is public,
and a demo sometimes runs on a server others can reach (a preview for a buyer); a password written here would open it.

**Safe by design.** Both workspaces are System Lab (sandbox) workspaces (ADR 0014): their WhatsApp number is on the lab
provider and their store is a lab store, so nothing is ever sent to a real person, store or courier. The command also
turns off mail, queued jobs and live updates while it runs. It is **re-run safe** (a second run finds the demo and
changes nothing) and `--fresh` deletes only the demo organisation, its lab workspaces and its accounts (by their exact
`@demo.trik.test` emails). It **refuses to run in production** whatever the flags: when `APP_ENV=production`, or when
`APP_URL` or `SESSION_DOMAIN` is on Trik's own domains. In any environment other than `local`, `testing` or `demo`, or
against a database that is not on this machine or a Docker service, it asks for `--i-know-this-is-not-production`.

## 5. Run the apps

| App | Command | URL |
|---|---|---|
| API | `cd apps/api && php artisan octane:start --port=8080` (or `php artisan serve --port=8080`) | http://localhost:8080 (health: `/healthz`, `/readyz`) |
| Queue worker | `cd apps/api && php artisan queue:work` | needed for real sends and the confirmation engine |
| Seller app | `cd apps/web && pnpm install && pnpm dev` | http://localhost:3000 |
| HQ (admin) | `cd apps/admin && pnpm install && pnpm dev` | http://localhost:3200 |
| Marketing site | `cd apps/landing && pnpm install && pnpm dev` (or `make landing`) | http://localhost:3100 |

The apps read the API address from `NUXT_PUBLIC_API_BASE` (default `http://localhost:8080/v1`). Octane runs with
FrankenPHP or Swoole; `php artisan serve` is enough for everyday work, but run the Octane probe (below) before a PR.

Sign in to the seller app with `owner@demo.trik.test` and the printed password. In HQ the two demo workspaces are hidden by default: tick
**Include System Lab workspaces** on the Workspaces page.

## 6. Run the tests

```bash
cd apps/api
vendor/bin/pint --test && vendor/bin/phpstan analyse     # style and static analysis (level 8, no ignores)
vendor/bin/pest                                          # architecture, unit and feature tests
vendor/bin/pest tests/Architecture                       # module boundaries only
vendor/bin/pest modules/Orders                           # one module
```

- **Database.** Pest needs a database called `trik_test` (user `trik`, password `trik`; `phpunit.xml` has the settings).
  Create it once: `docker compose exec postgres createdb -U trik trik_test`.
- **Two shards.** CI also runs the whole suite on two shards (`make replica-up && make shards-test`), with shard 2 reading
  from a replica. A test that touches tenant data must pass there too; use `useSecondShard()` in a test of its own.
- **Probes.** The black-box security probe runs against the API under Octane (needs Swoole locally):
  `php artisan octane:start --server=swoole --port=8099 &` then
  `python3 ../../tests/security/api_probe.py http://127.0.0.1:8099 --db "host=127.0.0.1 port=5432 user=trik password=trik dbname=<db>"`.
  Every new endpoint needs a probe (another workspace's data, permission escalation).
- **Web apps.** `pnpm lint && pnpm typecheck && pnpm test` in `apps/web`, `apps/admin` and `apps/landing`.
- Everything at once: `make lint test`.

## 7. The workflow: contract first

The API contract is `packages/contracts/openapi/trik.v1.yaml`. Change it first, then the code.

1. Edit the YAML. Lint it: `npx --yes @redocly/cli lint packages/contracts/openapi/trik.v1.yaml` (or
   `openapi-spec-validator`). `OpenApiCoverageTest` also fails when a route is not in the contract.
2. Regenerate the client types in **every** app that uses the contract: `pnpm api:types` in `apps/web` and in
   `apps/admin`. CI's "API types match the contract" fails otherwise.
3. Write the endpoint and its tests (including the other-workspace and permission cases), then the UI.

Branches are `feat/<area>-<name>`, commits follow Conventional Commits, and every change starts from an issue. See
[`CONTRIBUTING.md`](../../CONTRIBUTING.md).

## 8. Where things are

```
apps/api/
  app/                shared kernel: tenancy, sharding, idempotency, problem+json. Never depends on a module.
  modules/<Name>/
    src/Domain/         plain PHP: entities, value objects, rules
    src/Application/    use cases and the services other modules may call
    src/Infrastructure/ Eloquent models, listeners, console commands, clients
    src/Http/           controllers and routes
    database/migrations/  the module's tables (prefixed with the module name)
    tests/{Unit,Feature}/
    README.md           what it is for, what it publishes, what it listens to
  tests/Architecture/   Pest architecture tests that enforce the boundaries
apps/web/layers/        the seller app, one Nuxt layer per area (inbox, orders, confirmations, campaigns, …)
apps/admin/             Trik HQ for staff
apps/landing/           trik.chat
packages/contracts/     OpenAPI and event schemas
```

The rules the architecture tests enforce: a module uses another module's `Application` and `Domain` layers only (never
its models or tables), `Domain` has no framework code, `app/` never depends on a module, every table has exactly one
home (`config/shards.php`: the catalog or the shards), and every tenant table has row-level security. Create a module
with `make module name=Orders`; module list and layout: [`apps/api/modules/README.md`](../../apps/api/modules/README.md).

## 9. Where the docs are

| What | Where |
|---|---|
| This page, the product tour | `docs/getting-started` |
| Seller guides (Arabic and English, served at trik.chat/help) | [`docs/guides`](../guides) |
| HQ staff handbook | [`docs/guides/hq`](../guides/hq) |
| Operating the platform: deploy, backups, failover, alerts | [`docs/runbooks`](../runbooks) |
| Why it is built this way (ADRs) | [`docs/architecture/adr`](../architecture/adr) |
| API contract and events | [`packages/contracts`](../../packages/contracts) |
| Web UI kit | [`docs/frontend/ui-kit.md`](../frontend/ui-kit.md) |
| Rules for contributors and agents | [`CLAUDE.md`](../../CLAUDE.md) |

## 10. Common errors

| You see | Why | Fix |
|---|---|---|
| `could not connect to server` / connection refused on 5432 | the stack is not up, or `DB_PORT` does not match `POSTGRES_PORT` | `make ps`; `make up`; align the two ports |
| `No application encryption key has been specified` | no `APP_KEY` | `php artisan key:generate` |
| `permission denied for table …`, or `relation … does not exist` | migrated with the wrong role or not at all | `php artisan trik:migrate` (never plain `migrate`); `make reset` and start over if the database is in a bad state |
| `Class … not found` after pulling | new classes or modules | `composer install`, `composer dump-autoload` |
| `trik:demo` says the demo "exists without its organisation" | a half-deleted demo | `make demo args=--fresh` |
| `trik:demo` refuses | `APP_ENV=production` or a production domain in `APP_URL`/`SESSION_DOMAIN`, or an unusual environment or remote database | check `.env`; never run it against a real installation |
| lost the demo password | it is printed once and stored only as a hash | `make demo args="--fresh --with-hq"` (new logins) |
| the seller app shows network or CORS errors | the API is not on 8080, or its origin is not allowed | set `NUXT_PUBLIC_API_BASE`; add the origin to `CORS_ALLOWED_ORIGINS`, restart the API |
| HQ sign-in says "Those details are not right" | the password or code is wrong or expired, or the account is not staff | use a fresh code from the authenticator secret; check `php artisan trik:staff list` |
| HQ sign-in answers "not found" | Cloudflare Access is required (`PLATFORM_ACCESS_REQUIRED`) | leave it unset locally (it defaults to on only in production) |
| Pest cannot find the database | no `trik_test` database | create it (section 6) |
| CI "API types match the contract" fails | the contract changed without regenerating types | `pnpm api:types` in `apps/web` and `apps/admin` |
| a `dump.rdb` shows up in `git status` | Redis was started in the working directory | delete it; never commit it |
