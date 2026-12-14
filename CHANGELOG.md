# Changelog

All notable changes to this project are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org).
A version goes live when its GitHub release is published (see `docs/runbooks/deploy.md`).

## [Unreleased]

Planned as v1.5.0. Clear `failed_jobs` before releasing it, or expect a 10 to 30 minute migrate step
(`docs/runbooks/failed-jobs-alert.md`).

### Added
- **Help Center on trik.chat.** The seller guides in `docs/guides` are now public pages at `trik.chat/help` (Arabic) and
  `trik.chat/en/help` (English), built with the landing site: guides by topic, search that runs in the browser (Arabic
  spelling variants and digits included), a table of contents, previous/next and related guides. The in-app help links
  open these pages; their address is one setting (`NUXT_PUBLIC_HELP_URL`, default `https://trik.chat/help`). The edge
  image now copies `docs/guides` for the landing build.
- **Demo dataset and developer onboarding.** `make demo` (`php artisan trik:demo`) creates a demo organisation with two
  lab workspaces (Arabic fashion, English electronics), about 150 orders in every confirmation state and risk level, an
  inbox, consents, campaigns, results, a support ticket and, with `--with-hq`, an HQ login. Logins are made for each run
  (a random password unless `--password=` is given, a random authenticator secret) and printed once: nothing fixed is in
  the repository. Re-run safe, `--fresh` deletes only demo data, refuses production (`APP_ENV`, or Trik's own domains in
  `APP_URL`/`SESSION_DOMAIN`), sends nothing. New: `docs/getting-started/developers.md` and a 15-minute product tour.
- **Failed jobs alert** ([#500](https://github.com/abdo-shrief270/trik/pull/500)). Staff now hear when failed jobs keep
  growing. The 4.8 million row flood of #478 went unnoticed for days; this is the fix.
  - `platform:watch` runs every minute and keeps one state per signal in a new `platform_alerts` table.
  - Rate: 25 failures in 5 minutes opens an alert (1 or more is a warning). Total: 100,000 rows kept opens one.
  - Owner staff get an email, and a healthchecks.io URL (`platform_alert_url`) is pinged each good run and marked
    failed while an alert is open, so a dead scheduler is noticed too.
  - HQ Health shows a banner: stale, rate, held, too many kept. The queues table shows failures in the last 24 hours.
  - An alert stays open at least an hour after its last notice, so each owner gets at most 2 emails an hour.
  - Runbook: `docs/runbooks/failed-jobs-alert.md`.
- **Agent team** ([#499](https://github.com/abdo-shrief270/trik/pull/499)): 16 Claude agents as files in
  `.claude/agents/`, the roster and the board hand-off rules in `docs/agents/README.md`, and shared rules in `CLAUDE.md`.

### Changed
- HQ shows Western digits in Arabic, and sets the page direction (`lang`/`dir`), so Arabic now reads right to left
  ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- HQ `queues[].failed` counts the last 24 hours, up to 100,000. Before, it counted the whole table and ran for minutes
  in production (8.95 s on 2 million rows, now 0.9 s) ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- Dependabot updates `apps/web` and `apps/admin` together, and `apps/admin` is now covered
  ([#501](https://github.com/abdo-shrief270/trik/pull/501)).
- Agent fixes from the first parallel run: current-docs checks, release notes from `compare/<last tag>...main`,
  Western digit and live region rules, test pitfalls, performance recipes
  ([#506](https://github.com/abdo-shrief270/trik/pull/506)).

### Fixed
- Postgres refuses `payload::jsonb` on real queue payloads (a private property writes `\^@`). The HQ failed jobs filter
  `?job=` and the status page email signal failed on them. Both now read the payload as text, and `?job=` only looks at
  the last 14 days ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- The status page email signal ran for seconds during a flood. A partial index on mail failures makes it 0.2 ms
  ([#500](https://github.com/abdo-shrief270/trik/pull/500)).
- Admin type check failed on `main` after a Dependabot bump of `apps/web` alone (two copies of vue). Versions are aligned
  ([#500](https://github.com/abdo-shrief270/trik/pull/500), [#501](https://github.com/abdo-shrief270/trik/pull/501)).
- A flaky deletion test ordered audit events by a one second timestamp. It now also orders by id.
- The HQ 503 filter timed out ([#500](https://github.com/abdo-shrief270/trik/pull/500)).

### Security
- `?job=` reads are bounded (14 days, a cheap pre-filter first), and alert emails name the exception class only, never
  its message, because the message can quote what a seller or their customer typed.
- The alert URL is a secret: errors are logged by exception class only (Guzzle's message holds the URL).

### Operations
- New secret `platform_alert_url` (vault) and setting `PLATFORM_ALERT_URL`. Create a healthchecks.io check (period
  1 minute, grace 10 minutes).
- Two `create index concurrently` builds on `failed_jobs`, on every database. Clear the table first (owner decision).
- Admin CI now also runs when `apps/web` dependencies or Nuxt config change, and fails if nuxt, vue, vue-router or
  vue-tsc differ between `apps/admin` and `apps/web` ([#501](https://github.com/abdo-shrief270/trik/pull/501)).

## [1.4.0] - 2026-12-13

### Added
- Read replicas with zero stale reads, sharding by workspace (catalog plus shards, two-shard test suite), and a database
  HA layout with Patroni, etcd and HAProxy with a failover drill (ADR 0015; #479 to #482, #485).

### Fixed
- Confirmation reminders were queued without their workspace, and the status page showed a false outage (#478).
- The HQ workspace page crashed on load (#492).
- Small bugs from the status report: `##` order numbers, a 500 on `/auth/me`, the `X-Powered-By` header, 429 responses
  signing people out (#498).

### Security
- Laravel, Guzzle, Diactoros and Go advisories (13 Dec) (#493).

### Dependencies
- Laravel 13.45 and routine bumps in web, landing and the status worker.

## [1.3.2] - 2026-12-03

### Operations
- Ansible: deploy logins for other apps on the server (`app_users`) (#471).

## [1.3.1] - 2026-12-03

### Fixed
- Real-time publishes went to `/api/api/batch` in production (#469).

### Operations
- Shared host: other apps on the server are served through Trik's edge (#470).

## [1.3.0] - 2026-12-03

### Added
- Trik HQ: overview, workspaces and users, feature flags in the database, account timeline and diagnostics, suspend and
  reactivate, account actions, workspace deletion (two staff, 24 hours), system health with failed jobs and webhook
  replay, backups and release status, announcements and maintenance mode (#452 to #458).
- Public status API and the status page Worker on status.trikhq.cloud (#459, #460).
- Support access grants, internal notes (#461) and the help desk: in-app support requests and the HQ desk (#465).
- Confirmation report and cancellation reasons (#466).

### Operations
- Ansible: optional key-only root SSH login, tagged sections (#467).

### Security
- cross-spawn, tar and ws overrides past new advisories (#468).

### Dependencies
- Routine bumps (vue-router, web, TypeScript 6 in the status worker).

## [1.2.0] - 2026-11-29

### Added
- Live inbox, badges and board over Centrifugo (#409).
- Privacy policy and terms of service, Arabic and English (#408).
- Settings -> WhatsApp (connect, disconnect, templates) and a setup checklist (#411, #412).
- Two-step sign-in with an authenticator app (#410).
- Trik HQ foundations and its own domain, trikhq.cloud: staff, admin guard, audit log (#435, #436).
- The System Lab: synthetic webhooks traced end to end, journeys, a full system check, load runs (#442, #444, #445).

### Security
- Secret scanning, dependency audits, govulncheck, SBOM and Dependabot in CI (#448).

### Fixed
- Month-end overflow in the partitions test (#451).

### Dependencies
- Routine Actions and TypeScript bumps.

## [1.1.0] - 2026-11-28

### Added
- Invite people by email and join with a one-time link (#407).
- PostgreSQL backups: pgBackRest, WAL archiving, encryption and a restore drill (#406).

## [1.0.1] - 2026-11-28

### Fixed
- Unique route name for the EasyOrders callback; the v1.0.0 deploy failed on it (#404).

## [1.0.0] - 2026-11-28

First production release.

### Added
- Laravel 13 API: modules, workspaces with row level security, sign-in, roles and permissions, API conventions and the
  OpenAPI contract.
- WhatsApp provider layer (360dialog, Meta Cloud), webhook intake.
- Organizations above workspaces, with roles, people and audit logs.
- Inbox: one conversation per customer, the 24 hour window, badges for the workspace switcher.
- Orders from every source, the confirmation engine over WhatsApp with reminders and escalation, and the confirmation
  board with bulk actions.
- Commerce: Shopify app (OAuth, webhooks, 90 day backfill, privacy webhooks, write-back) and the EasyOrders connector.
- Refusal risk score, explainable, from the seller's own data; pilot results.
- Web app (inbox, board, orders, stores, risk, privacy) and the landing site at trik.chat.
- Production on one server: compose, edge, Ansible, release based deploy pipeline, email.

### Security
- Review findings fixed (3 high, 10 medium, 7 low) and a second round (proxy IPs, cursors, webhook throttles).
