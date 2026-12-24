# Hand-off: agent team work in progress (2026-12-14)

> **Closed.** Every pull request below was merged on 2026-12-14. Kept as an example; what is current is in `CLAUDE.md`,
> "Where things stand".

Read this after `CLAUDE.md` and `docs/agents/README.md`. It is the checkpoint of a session that ran the agent team on
several features in parallel. Everything below is on GitHub (branches and PRs); nothing lives only on the old machine.

## 1. Start here (new session)

1. **Machine.** The old box had 1 CPU and 4 GB RAM. Ten agents running builds and test suites drove the load to 90 and
   filled the disk, so plan for at least 4 CPUs, 8 GB RAM and 40 GB of free disk. Even then, run **at most 4 heavy
   agents at once**: test suites, `composer install`, `pnpm install` and Postgres benchmarks are the heavy part.
   Reviews and planners are light.
2. **Local stack** (see CLAUDE.md "Running things"): PostgreSQL 19 and Redis 8 (`docker compose up -d postgres redis`),
   `composer install`, `pnpm install` in apps/web and apps/admin, `php artisan trik:migrate`. Each agent uses **its own
   test database** (`DB_DATABASE=trik_test_<track>`), created once with the owner role. Track B's tests also want the
   Redis pair: `infra/docker/redis/pair.sh up`.
3. **Agents** load from `.claude/agents/` at session start, so spawn them by name (`trik-backend`, …). Merge PR #517
   (agent-file fixes from this run) first, so the new session starts with them.
4. **Orchestrate** per `docs/agents/README.md`. ClickUp has a daily connector limit (100 calls/day on the current plan);
   when it's unavailable, agents return their hand-off as text.

## 2. Merged on main (this run)

#499 agent team · #500 failed-jobs alert · #501 Admin CI on web deps + Dependabot grouping · #502 HQ per-account limit
overrides (closes #424) · #506 agent fixes · #507–#509 Dependabot · #510 changelog + failed-jobs runbook.

## 3. Open PRs, and exactly what's next

Every PR goes plan → (architecture) → implement → security → a fresh code reviewer → QA → merge → docs. "Light" review
mode (read the diff, use CI as the evidence, run nothing locally) worked well for re-reviews.

| PR | Track | Branch / head | State | Next |
|---|---|---|---|---|
| #505 | A: off-server backups (#352) | `feat/backups-repo2` @ 7d35043 | Security, review, polish and QA all passed. Conflicts with main after #502. | Take `wip/a-backups-merge-main` (05820c7: main merged, conflicts resolved, unverified). Regenerate both `api.d.ts` with `pnpm api:types`, validate OpenAPI, push it to `feat/backups-repo2` (fast-forward), wait for CI, merge. |
| #513 | B: Redis roles (#361) | `feat/redis-roles` @ 1f879a5 | Security fixes done. The code review's blocking item (idempotency must keep **2xx only**) and the nice-to-haves were pushed in 1f879a5, but **3 new tests in RedisRolesTest failed in CI** (queue restart/pause signals on the durable store). | Continue from `wip/b-redis-roles-review` (f7de2da: an unfinished fix for those tests). Make CI green, then a light re-review, QA, merge. **Merge track G first** if it's ready (G owns WorkspaceStatus/Features; B was told not to touch them). |
| #512 | C: APP_KEY rotation (#362) | `feat/app-key-rotation` @ 69e046d | Implemented, CI green. The security review was mid-way. | Take `wip/c-app-key-security` (28d7ab5): `zend.exception_ignore_args` in the Dockerfile, Ansible `no_log`/`diff: false` on `.env`, a ReencryptSecrets change + proof test, runbook/OpenAPI edits, all unverified. Finish the security review on top of it, then review, QA, merge. |
| #511 | E: 24h window template picker (#60) | `feat/inbox-24h-window` @ e92a52d | Security reworked; review approved; review follow-ups pushed (360dialog paging, send time budget, exact language, control characters, copy). | Check CI on e92a52d, a light re-review of the follow-up commit, QA (see the review's "test hardest" list in the PR), merge. Note the Idempotency overlap with #513: #513's 2xx-only rule supersedes #511's "don't store 429". |

## 4. Work in progress on `wip/` branches (no PR yet)

| Branch | Track | What's there | Next |
|---|---|---|---|
| `wip/g-cache-generation-keys` | G: cache refill race (#514) | 3abd3c0: the `App\Support\Cache\Generational` helper, PlatformAccountLimits refactored onto it, WorkspaceStatus (`ws-suspended:{id}:{gen}`), Features and Maintenance on it, DB::listen race tests, an architecture test, a design note. **Tests not run yet.** | Rename the branch to `fix/cache-generation-keys`, run the tests, fix, open the PR ("Closes #514"), then security (mandatory) → review → QA. Merge before #513. |
| `wip/i-failed-jobs-search` | I: failed-jobs search in time slices (#504) | 7ac636f: FailedJobsPage, a slice loop (6 h adaptive, 15 min to 24 h, 2 s budget, 1 s per slice), `meta.partial` / `meta.searched_back_to`, OpenAPI + types, HQ "Keep searching" states (ar/en), FailedJobsSearchTest, a probe. **Lint and tests not finished.** | Rename the branch to `perf/failed-jobs-search`, run checks, open the PR ("Closes #504"), then trik-performance measures on a scaled dataset (1 M+ rows; see `docs/perf/2026-12-14-failed-jobs-watch.md`). |

## 5. Planned, not started (plans by trik-planner)

### F: HQ views for support (#515), about 1 day, branch `feat/hq-support-views`

Exists already: `PlatformAudit::record()` stores target and data, and `AuditController` returns them (filters: staff,
workspace, action; no `target_id`). `audit.vue` shows no target or data. `UserDirectory::find()` returns
`tokens[].created_at`, but the page hides it. `admin_workspace_detail` already emits numbers' `connected_at`.
Password resets write nothing: `PasswordResetController::reset()` fires `PasswordReset` only.
- **F1** (backend, P0, 3 h): a `user.password_reset` audit row (actor system, target user, no token, password or extra
  IP), and `password_reset_at` in AdminUserDetail. Failed resets write nothing.
- **F2** (backend 1.5 h + frontend 2.5 h, P0): `target_id`/`target_type` filters (an index on `(target_id, at)` if
  missing; OpenAPI first). Target column linking to the user or workspace; a Details column from an allow-listed
  `auditDataSummary()` (from/to, identity_checks, role, status), never rendered as HTML; Western digits; ar/en.
- **F3** (frontend, P1, 2 h): token "created …" on the user page, plus a "Recent security changes" block (last
  password reset, email change, 2FA reset) linking to the filtered audit.
- **F4** (frontend, P1, 1 h): a connected-at column in the workspace's Numbers table (add it to the schema if missing).
- **F5** (backend, P1, 45 min): update `docs/runbooks/two-factor-reset.md` (its "Stop first" table) and the Platform
  README.
- **Open question:** Support lacks `platform.audit.view`. Default: a narrow `platform.users.audit` permission
  (one user's security rows only) granted to Support.

### H: ops alerts, about 1.5 days, branch `feat/ops-alerts`

`PlatformAlerts::check()` is already generic (compare-and-set, claim, hold, reminder, recovered; `platform_alerts.key`
is free text, no migration). The failed-jobs parts are specific: FailedJobsWatch, AlertLevel, PlatformAlertNotice copy,
failedJobsSnapshot, and `AlertChannels::healthy()`.
- **H1** (P0, 3 h): an `Application\Alerts\AlertSource` interface (keys, read, rule, hold/remind) and an `OpsWatch`
  loop (try/catch per source: an unreadable source means unknown, never ok or alert). Wrap failed jobs as a source
  with no behaviour change. `healthy()` pings only when no key of any source is in alert.
- **H2** (P0, 3 h): new sources.
  - `queue.lag.<queue>`: oldest pending job older than 300 s, recovers under 120 s.
  - `webhooks.backlog`: oldest delivery older than 600 s, or 5,000 or more pending; recovers under 300 s and 2,500.
  - `scheduler.overdue`: a critical task overdue by more than 5 min, excluding `platform:watch` (the dead man's switch
    covers a dead scheduler); `critical_tasks` is a config list.
  - `backups.stale`: `checked_at` older than 30 min, or `ok=false`, or no full backup in 36 h.
  - All keys: hold 60 min and reminder 60 min, except backups with a 24 h reminder. Warn at half the threshold
    (shown in HQ only).
- **H3** (P1, 1.5 h): per-family email copy (counts and names only); `PlatformAlerts::snapshot()` exposed as `alerts[]`
  in `/admin/health` (OpenAPI first).
- **H4** (frontend, P1, 1.5 h): an HQ banner list, reusing #500's look; the failed-jobs banner stays as is.
- **H5** (P2, 1 h): a Redis memory source (`maxmemory` 0 means unknown, never alert). Per instance after #513.
- **H6** (P1, 1 h): `docs/runbooks/ops-alerts.md`, Platform README, a probe.

### J: Campaigns v1, about 5 days in 2 PRs, start after #511 merges

Found: the Campaigns module is empty. `SendBroadcast` exists (whatsapp_broadcast_sends, chunks of 200, dedupe, the
daily cap from #502, `BroadcastProgressed`). The lab fence holds. **Contacts has no consent, opt-in or tags.**
MessageCosts is a stub, so there are no prices. SendBroadcast has no cancel or schedule.
- **J1** (0.75 d): a `contacts_consents` ledger (RLS, shard home) plus `ContactConsents`. Revoked contacts are never
  in an audience; the reader streams 100k contacts in constant memory.
- **J2** (0.5 d, WhatsApp specialist): STOP words on inbound messages revoke consent (stop, unsubscribe, إلغاء
  الاشتراك, ايقاف, توقف; exact normalised match; idempotent; one query per webhook batch).
- **J3** (1 d): `campaigns_campaigns` and its API, OpenAPI first.
  - Routes: `POST/GET/PATCH /v1/campaigns`, `/preview` (count), `/send` (`idempotency:required`,
    `schedule_at?`), `/cancel`.
  - Permissions: `campaigns.view|create|send|cancel`, owner and admin only.
  - Templates: approved MARKETING/UTILITY only (#511's NumberTemplates).
- **J4** (1 d): orchestration.
  - `StartCampaign`: freezes the audience and streams it into SendBroadcast.
  - A scheduler tick over `Shards::shardOwners()` starts due campaigns.
  - `CancelBroadcast` and `BroadcastStats` in WhatsApp, plus counters from BroadcastProgressed.
  - Pre-check the cap: refuse cleanly rather than leave the campaign in "sending".
- **J5** (1.5 d, frontend, stacked PR): `apps/web/layers/campaigns` with a list, a wizard (template → audience + count
  → review → send or schedule) and a detail page with live counters and cancel; ar/en, RTL, phone width. **Done**
  (`feat/campaigns-web`): also the consent import page and the consent section on the inbox's customer panel.
- **J6** (0.5 d): probes, arch tests, READMEs, a System Lab scenario.
- **Defaults pending Abdo's answer:**
  - consent is seller-attested (a manual flag or CSV import with "I have opt-in proof");
  - STOP revokes, with no auto-reply;
  - UTILITY templates may go to existing customers without opt-in, except those who opted out; MARKETING needs opt-in;
  - no cost estimate in v1;
  - all opted-in contacts only, with tags later (#124).

## 6. Follow-up issues opened this run

#503 streaming replica · #504 failed-jobs search (track I) · #514 cache refill race (track G) · #515 HQ support views
(track F) · #516 per-account idempotency entry budget.

## 7. Abdo's decisions and production steps (🔒)

- **Release v1.5.0** (#500 and whatever has merged). Before publishing:
  - run `TRUNCATE failed_jobs;` on the catalog database (otherwise the migrate step builds two indexes over about
    4.8 M rows, 10 to 30 minutes);
  - create a healthchecks.io check (period 1 min, grace 10 min) and set `platform_alert_url` in the vault.
- **A (after merge):** R2 bucket and token (IP-filtered; a write-only token is impossible), the five `backup_s3_*`
  values in the vault, then **release first** and run Ansible `--tags app,backups` after it, then `drill 2`.
- **B (after merge):**
  - check `free -h` / `docker stats` on the server;
  - add `redis_cache_password` and `redis_admin_password` to the vault (every Redis password at least 20 characters);
  - do the cutover from the runbook (steps 2–6 in one sitting) after the release.
- **C:** the tooling only. A real rotation is Abdo's job; pin `shopify_lab_secret` in the vault first.
- **Questions with defaults already in the code:**
  - the HQ job filter is case-sensitive;
  - the inbox allows marketing and utility templates only;
  - 120 template sends a minute per workspace;
  - a failed restore drill does not count as "due";
  - no untouchable backup copy yet;
  - Trik stores no personal or owner phone, so the 2FA WhatsApp identity check may not be possible.

## 8. Lessons from this run (also folded into the agent files)

- Pin contract names (fields, env names) in both prompts when two agents share a branch. Push fast-forward only;
  rebase onto the shared branch, never onto main.
- A conflicting (`dirty`) PR runs no CI: merge main into the branch and resolve the OpenAPI file as data.
- Many parallel PRs touch `trik.v1.yaml` and the generated types, so expect a conflict after every merge. Merge one at a
  time and update the next PR before merging it.
- GitHub refuses APPROVE on own-account PRs: the reviewer posts a COMMENT starting with "Verdict: …".
- Security and code review found real bugs in every track (PII in alert emails, Redis ACL gaps, cache races, idempotency
  growth, a template approval bypass). Keep both stages, and keep the fresh reviewer.

## 9. Prompt to start the new session

```
Read CLAUDE.md, docs/agents/README.md and docs/agents/HANDOFF.md. You are the orchestrator of Trik's agent team.
First merge PR #517 (agent-file fixes) if CI is green. Then continue the work in HANDOFF.md §3–§5, in this order:
1) #505: finish the main merge from wip/a-backups-merge-main, CI green, merge.
2) Track G from wip/g-cache-generation-keys → PR (Closes #514) → security → review → QA → merge.
3) #513: fix the 3 failing RedisRolesTest tests (start from wip/b-redis-roles-review), re-review, QA, merge after G.
4) #512: finish the security review from wip/c-app-key-security, then review, QA, merge.
5) #511: re-review the follow-up commit, QA, merge.
6) Track I from wip/i-failed-jobs-search → PR (Closes #504) → performance → review → QA → merge.
7) Then start tracks F and H from their plans (§5), and J after #511 is merged.
Run at most 4 heavy agents at once, each in its own worktree with its own test database. Merge PRs that pass security,
a fresh code review and QA with green CI; never release or touch production (that's Abdo's). After each merge, update
the next PR from main before merging it. At the end, trik-docs updates CHANGELOG.md and the docs, and trik-devops
drafts the v1.5.0 release notes.
```
