# Platform module

Platform administration for Trik staff (superadmin), designed in [ADR 0013](../../../../docs/architecture/adr/0013-platform-administration.md). Epic #414. This is phase **A0, the foundations**:
- who is staff;
- how they get in;
- what gets recorded.

Viewing, control, support sessions and maintenance build on it (#419–#434).

## Staff

- `platform_admins` holds one active role per user: **owner, admin, support, engineer, finance** (`Domain\PlatformRole`), each mapped to the `platform.*` permission catalogue.
- Staff are **granted only on the server**, never over HTTP:

```bash
php artisan trik:staff grant mona@example.com support --note="pilot support"   # needs two-step sign-in on
php artisan trik:staff revoke mona@example.com
php artisan trik:staff list
```

## Demo dataset (`trik:demo`, also `trik:seed-demo`)

`php artisan trik:demo` (or `trik:seed-demo`, #93; `make demo` from the repository root) builds a demo organisation, "Trik Demo", for sales demos and
new developers: two System Lab workspaces (an Arabic-first fashion store and an English electronics store), owner, admin
and agent logins, a connected lab store, about 150 orders in every confirmation state and risk level, inbox
conversations, consents (with STOP requests), a draft and a completed campaign, and, with `--with-hq`, an HQ owner
account. The code is `Application/Demo` (`DemoDataset`, `DemoData`, `DemoGuard`).

- Sandbox workspaces only: the number is on the lab provider and the store is a lab store, so nothing is ever sent. The
  command also turns off mail, queued jobs and live updates while it runs.
- No fixed credentials (the repository is public, and a demo may run on a reachable preview server): the password is
  random for each run unless `--password=` gives one (12 characters or more), the HQ account exists only with
  `--with-hq` and its authenticator secret is random. Both are printed once, when the demo is created, and stored only
  as a hash and an encrypted secret. Lost them? `--fresh` recreates the demo with new ones.
- Re-run safe: a second run finds the organisation and creates nothing. `--fresh` deletes the demo organisation (the
  "Trik Demo" organisation owned by `owner@demo.trik.test`, never a seller's own organisation of the same name), its lab
  workspaces (it refuses if one is not a lab workspace) and the demo accounts (matched by their exact `@demo.trik.test`
  emails), then recreates them; nothing else is touched.
- It never runs in production: not when `APP_ENV=production`, and not when `APP_URL` or `SESSION_DOMAIN` is on
  `trik.chat` or `trikhq.cloud` (production's database host is the Docker service name `postgres`, so the database check
  alone can't tell). In an environment other than local, testing or demo, or with a database that is not on this machine
  or a Docker service, it needs `--i-know-this-is-not-production` (`DemoGuard`).
- It uses other modules' Application classes (organisations, workspaces, lab numbers and stores, orders, consents,
  campaigns, tickets, staff). The history a real run takes weeks to write (messages, conversations, confirmation runs,
  risk assessments, delivery results) is inserted directly with realistic times; a schema change that breaks it fails
  `tests/Feature/DemoDatasetTest.php`.

### Factories and Egyptian fake data (#93)

`Application/Demo/EgyptianFake` makes up Egyptian customers from `DemoData`: Arabic or English names, mobiles in Trik's
stored form (`201[0125]…`, or the typed `01…`), weighted governorates and full addresses, and products with prices in
piastres. Factories use it: `Contact::factory()`, `Order::factory()` (states `confirmed`, `cancelled`, `delivered`,
`prepaid`; its contact has the same phone and name) and `Conversation::factory()` (`closed`), besides the existing
`User` and `Workspace` factories. They write rows only (no timeline, items, messages or events: use the modules'
Application classes for those) and must run inside a workspace (`TenantContext::run`), like any tenant model.

## Getting in (`/v1/admin`)

| Layer | What |
|---|---|
| Cloudflare Access | Every admin request carries Cloudflare's JWT (`Cf-Access-Jwt-Assertion`). `CloudflareAccess` verifies it: RS256 against the team's keys (cached an hour), audience = the AUD tag, issuer = the team, not expired, and the **same email** as the staff member. Required in production (`PLATFORM_ACCESS_REQUIRED`); missing `PLATFORM_ACCESS_TEAM_DOMAIN` or `PLATFORM_ACCESS_AUD` there means no admin access at all |
| Admin sign-in | `POST /v1/admin/session`: email, password and an authenticator code. Every failure is the same 422; 5 tries per email per 15 minutes. It gives a bearer token with the single ability `platform`, 8 hours at most |
| Token separation | An admin token **doesn't authenticate outside `/v1/admin`** (`Sanctum::authenticateAccessTokensUsing`). A normal token, a browser session, or nobody gets **404** on admin routes: the API doesn't advertise itself |
| `platform` middleware | Staff (not revoked), two-step sign-in still on, 30 idle minutes, 120 requests a minute per session. It sets `StaffContext` for the request. Revoked staff lose access at their next request (the token is deleted) |
| Step-up | `platform.step-up` on sensitive routes: a code from the last 10 minutes (`POST /v1/admin/step-up`; signing in counts). Otherwise 401 `step-up-required` |
| Permissions | `can:platform.…` answered by `PlatformGate` from the staff role, never from workspace or organization roles |

No `throttle:` middleware on authenticated admin routes: Laravel runs throttles before `platform`, so a stranger would see 429 instead of 404. Sign-in uses the named limiter `platform-sign-in`.

## The platform audit log

`platform_audit_events` keeps:
- every admin request, reads included (the `platform.audit` middleware);
- every action, recorded inside its own transaction: who, what, which tenant, why, IP, user agent, and the Cloudflare identity.

It's **append-only**:
- the app role may only insert and read, on the parent and on every monthly partition (`AuditLockdown`, which runs after each partition is created);
- `platform:maintain` (daily at 02:20) creates partitions ahead and drops those older than 24 months.

**Reading it (#515):**
- **`GET /admin/audit`** (`platform.audit.view`: owner, admin) filters by `staff_user_id`, `workspace_id`, `action`, `target_type` and `target_id` (index `platform_audit_events_target_idx` on `(target_id, at desc)`). Each row has `data_summary`: `PlatformAudit::dataSummary()` keeps only `from`, `to`, `identity_checks`, `role` and `status`, as plain strings of at most 200 characters (HQ renders them as text, never HTML); everything else in `data` stays out of the summary.
- **`GET /admin/users/{id}/audit`** (`platform.users.audit`: owner, admin, **support**) is the narrow view for support: only rows whose target is that user and whose action is a security change (`SecurityChanges::ACTIONS`: `user.password_reset`, `user.email_changed`, `user.two_factor_reset`, `user.sessions_revoked`, `user.suspended`, `user.reactivated`, `user.verification_resent`), with time, actor, action, reason and `data_summary`; never the request (IP, user agent) or the raw `data`. Filter with `action` (one of those). Support still can't read the full log (default chosen for #515; Abdo may change it).
- **Password resets** a seller makes from the reset email write `user.password_reset` (actor `system`, target the user, no staff id, `request` = `{"via": "password_reset"}`: never the token, the password or the IP). `SecurityChanges` listens to Laravel's `PasswordReset`, which Identity fires inside the reset's transaction, so the new password, the sign-outs and the row commit together; a failed reset writes nothing.

## Viewing and feature flags (A1: #419, #420; #422)

**Screens:**
- **`GET /admin/overview`:** sign-ups, orders and confirmations per Cairo day, active workspaces, numbers and stores, messages and failure codes (24 h), the real webhook backlog, failed jobs. Cached for 5 minutes.
- **`GET /admin/workspaces`** (search by id, name, member email or number digits) and **`/admin/workspaces/{id}`:** members, flags, the setup checklist, numbers (with `connected_at`), stores, orders, confirmations and the inbox, as counts.
- **`GET /admin/users`** and **`/admin/users/{id}`:**
  - verification, two-step sign-in and staff role;
  - workspaces and organizations;
  - sessions (device and network a.b.\*.\* only, never the full IP);
  - token names, when each was created and last used (never a token itself);
  - the sign-in lock;
  - the last security changes, from the audit log (#515): `password_reset_at`, `email_changed_at`, `two_factor_reset_at` (null when none), what the 2FA-reset runbook's "Stop first" table checks.

**How it reads:**
- **Metadata only (ADR 0013 §4).** Registry tables (workspaces, organizations, members, users, sessions, tokens) are read directly. Anything inside a workspace comes from owner-owned `SECURITY DEFINER` functions: `admin_overview`, `admin_workspace_metrics`, `admin_workspace_detail` and `admin_workspaces_by_number`.
- **What never comes back:** message bodies, customer names, phones or addresses, credentials, secrets. Tests check this against a real customer message and a real provider credential.
- **Lab workspaces and lab numbers are left out** of every figure.

**Timeline and diagnostics (#421):**
- **`GET /admin/workspaces/{id}/timeline`** (`platform.workspaces.view`): up to 300 events, newest first.
  - Milestones: created, owner signed up, numbers connected or disconnected, stores connected, uninstalled or backfilled, first order, first confirmation.
  - Problems per Cairo day: send failures by Meta code, failed confirmations, store webhook errors.
  - Team events from the workspace audit log, and staff actions from the platform audit log, with their reason.
  - Actions and ids only, never the audit `data`.
- **`GET /admin/workspaces/{id}/diagnostics`** (`platform.diagnostics.view`):
  - per number, the last 50 sends: status, template, Meta code, recipient masked (`+2010•• ••• 678`), never the text;
  - per store, the last 50 problem deliveries: topic, outcome, attempts, the error cut to 200 characters, never the payload;
  - failed and escalated confirmations.
- **How it reads:** from `admin_workspace_timeline`, `admin_number_sends`, `admin_store_problems` and `admin_confirmation_problems`, which check that a number or store belongs to the workspace asked about.

**Feature flags (#422, v2):**
- **`PUT /admin/workspaces/{id}/features/{feature}`** with `enabled` true, false or null (back to the rules), an optional `ends_at` (the override stops counting then) and a reason. It needs `platform.flags.manage` and step-up, and is audited as `flags.changed` with before and after. **`GET /admin/workspaces/{id}/features`** (`platform.workspaces.view`) lists every feature with the deciding `rule` and its `detail`.
- **Clients (#32):** `GET /v1/workspace/features` gives the seller apps the same answer for every feature (Workspaces README).

### Feature flags v2 (FLAGS.md)

Publish the full app once, then decide here who sees each feature and when.

**Who wins, in order** (`App\Support\Features\Features::decide()`, used by `enabled()`, `all()` and the `feature:` middleware; it returns the result and the deciding rule, `Decision`):

| # | Rule | Notes |
|---|---|---|
| 1 | `emergency` | The feature is stopped for the whole app, System Lab and overrides included |
| 2 | `override` | The workspace's own override in `workspace_features`, on or off, until its `ends_at` (evaluated when read) |
| 3 | `lab` | System Lab workspaces have everything |
| 4 | the feature's rule | `off`; `picked` / `not_picked`; `plan` / `not_in_plan` (the workspace's plan, from Billing's `billing_feature_plan()`; `trial` while trialing; picked customers too); `everyone`; `plans` and `everyone` in percent steps (`rollout_waiting` outside the step) |
| 5 | `default` | No rule (or a rule whose state is `default`): config `trik.features.*`, exactly as before |

Then every need declared in `App\Support\Features\Dependencies` must be on, or it is off (`needs`, with the need), **once HQ decides either of the two**: for a feature whose rule has a state other than `default`, and for any feature when a rule or an emergency off is what turned the need off. Without that a feature keeps today's behaviour (a rule that only labels, pauses or picks changes nobody's features; picks count once the state isn't `default`), so **deploying v2 changes nothing**: `FeatureFlagsV2Test` compares every answer with the old resolver on empty tables.

**Rules and their timeline (catalog registry tables, no RLS):**
- `platform_feature_rules`: one row per feature HQ manages (stage label `internal|pilot|beta|live`, what sellers without it see `hidden|locked|coming_soon`, the expected date of a "coming soon", the pause, the emergency off).
- `platform_feature_changes`: who gets it (state, plans, percent) as a timeline of changes made now, at a date, or one per step. `App\Support\Features\Rule::fold()` applies every change whose time has come, in order: **dates are evaluated when read**, so a release happens at its minute even if the scheduler is down, and the cache never needs to expire at a release. A change made ahead of its time (`scheduled`) waits while the feature or all releases are paused; a change made now always applies.
- `platform_feature_picks`: picked customers (on any plan, outside the steps; an override still wins).
- `platform_feature_controls`: "pause all releases".
- A workspace's place in a percent step is `Rollout::place()`, a stable hash of feature and workspace (0–99): raising the percent never turns anyone off. A step planned ahead never lowers the percent (after "everyone now" the waiting steps change nothing); only a change made now does.

**Caching:** the app-wide rules are one Generational entry (`features-registry`), each workspace's overrides, picks, sandbox flag and plan another (`features-v2`; every change also bumps the previous release's `features`). Billing's `AccessCache::invalidate()` (every subscription write) bumps the workspace's entry. Within a request or job the entries are kept in a scoped memo (`Memo`, at most 2 s, dropped by this process's own changes), so resolving every feature is one cached read and no query; filling the cache is two statements, plus the plan from the workspace's shard only while some feature is (or is scheduled to be) sold by plan. The rules entry keeps one folded change per feature plus those still to come, however long the history. Cache down: read from the databases, never a default. The plan can't be read (its shard is away): features sold by plan are off, the rest answers as usual, and nothing is cached.

**HQ API (`FeaturesController`; reads `platform.workspaces.view`, changes `platform.flags.manage` with a reason, audited as `features.*` with target `feature`):**

| Route | Step-up | What |
|---|---|---|
| `GET features`, `GET features/{f}` | | The list with each rule now and how many non-lab workspaces have it; one feature with workspaces per rule, its changes (done, scheduled, held, cancelled), picks, needs, needed-by and its last 50 audit entries |
| `POST features/{f}/preview` | | How many workspaces a change turns on and off per feature (the feature and its dependents) once fully applied (`turns_off` also counts who would lose it between steps), and the needs that would keep it off. Counts run the resolver itself over every workspace (`FeaturePopulation`) |
| `PATCH features/{f}` | yes | `state`, `plans`, `percent`, `at` or `steps` (each a higher percent and a later time), `stage`, `seller_view`, `expected_at`. A change a need would keep off: 409 `feature-needs` unless `with_needs`, which widens each need in the same change; whoever would lose the need, or is picked for the feature, is picked for the need. A plan taken out while workspaces on it have the feature: 422 `choice-required` (use the plan matrix) |
| `PUT/DELETE features/{f}/picks/{ws}` | yes | Picked customers (`features.picked`, `features.unpicked`) |
| `POST features/{f}/pause`, `/resume`, `/rollback`, `/emergency-off`, `/emergency-lift` | yes | Resume moves the waiting changes later by the length of the pause (steps keep their spacing). Roll back sets a lower percent now and pauses |
| `PATCH/DELETE features/{f}/changes/{id}` | yes | Reschedule or cancel a change that hasn't happened yet (409 `change-applied`; 422 `steps-out-of-order` past a neighbouring step) |
| `GET features/releases`, `POST features/releases/pause`, `/resume` | pause/resume | The calendar (at most 120 days) and "pause all releases" |
| `GET features/plans`, `POST features/plans/preview`, `PUT features/plans` | PUT | The plan matrix with the plans' workspaces and existing limits; changes are `platform.plans.manage` (the owner). A plan losing a feature its workspaces have needs `keep`: `renewal` (an override until each term ends), `forever` (an override with no end) or `lock`; a feature added to a plan without its needs is a 409 `feature-needs` |

**The scheduler (`platform:features-tick`, every minute):** writes `features.release_ran` for each scheduled release whose time came, removes overrides whose end passed (`flags.override_expired`) and sends the "tell me" notices (Workspaces `FeatureViews`). It never decides a release.

**Before rolling back to a release without v2:** `platform:features-rollback-guard` shows, and with `--apply` stores, an override off wherever that release would turn on what a rule, an emergency off, a need or an override's end keeps off, and turns `ad_spend` off where it is on unless `PROFIT_AD_SPEND_DRIVER=live` (v1.7.0 would show invented spend). The overrides end after 24 hours, which that release ignores and this one keeps to; `--clear` removes them at once.

Turning a feature off never deletes data: each module keeps its data and its waiting work as it does today. `deposit_links` and the other features refused in production by code stay refused whatever a rule says.

Not built yet: the email to owners 7 days before a plan change locks a feature, "pause by itself if errors pass 2%", per-step health figures, and notices to sellers when a feature turns on for everyone (the UI shows "new since").

**Two staff on one feature.** Every feature has a `version` (`FeatureVersions`: a hash of its rule and changes; `none`
without a rule). A change, pause, resume, roll back, lift, reschedule or cancel may send `expected_version` (the plan matrix
`expected_versions`, per feature): 409 `feature-changed` with the feature as it is now (`current`) when it changed since.
Changes to one feature run one at a time (an advisory lock). Emergency off takes no version and waits for nobody.

### Start a shop

HQ › a workspace › **Start**. `StartShop` is one page and one request:

| Route | Permission | What |
|---|---|---|
| `GET workspaces/{ws}/start` | `platform.workspaces.view` | `features`: the starting set (`Domain\StarterSet`, every kind of shop), on or off here and why; `steps`: Confirmation's `SetupSteps::forStaff()`, the seller's own home checklist with dates and counts; `connections`: `ServerConnections`, what this server is connected to; `store`: where the shop sells, as far as Trik can tell. Calls nothing outside Trik; `?check=whatsapp`, sent by a button, asks WhatsApp whether the confirmation message is approved when Trik doesn't know |
| `POST workspaces/{ws}/start` `{store, reason}` | `platform.flags.manage` + step-up | Turns the set of that kind of shop on; answers the same page with `result` (`turned_on`, `not_on`) |

- It writes an override per feature through `WorkspaceFeatures::turnOn()` (its own transaction and `flags.changed` audit entry, with
  `set`), the needed ones first. What is on already is left to its rule. One that can't be saved is `not_saved` and what needs it
  waits (`needs`); the others stand. The same request again does only what is left, and records nothing when nothing is left.
- Why one stays off: `emergency` (the override is kept: it starts when the stop is lifted), `turned_off` (an override off by staff:
  never undone, checked again under the lock `set()` takes), `not_in_plan`, `needs`. A pause doesn't stop it (`paused` says so).
- `ServerConnections` asks each module's own `ready()`: yes or no from the configuration, never a value, stand-ins never count, nothing
  is called. For the virus scanner, ClamAV's default address (`127.0.0.1`) counts as not set up.

## The refreshed HQ screens (ui-refresh `API-HQ.md`)

What the approved HQ and status screens read and do, on top of the routes above. Same rules: metadata only, never
message text; every write needs a reason and a fresh code and is audited; no new way to act as a seller; nothing here
deploys or rolls back (production changes only through a GitHub release).

| Route | Permission | What |
|---|---|---|
| `GET workspaces?plan=&state=&needs_look=` | `platform.workspaces.view` | Each row also has `plan`, `plan_name`, `state` (`trial`, `trial_ended`, `active`, `past_due`, `cancelled`, `expired`, `no_plan`, `suspended`, `lab`), `trial_ends_at`, `owner_name`, `last_active_at` (newest of the last order, the last message and the members' last token use) and `needs_look` (`past_due`, `number_quality_low`, `no_number` a day after sign-up, `no_recent_orders` in 5 days, `trial_ending` within 3 days; never for lab or suspended workspaces). From `admin_workspace_signals(ids)` on each shard. With a plan, state or needs-look filter, the newest 5,000 workspaces matching the rest are checked (`WorkspaceDirectory::FILTER_SCAN`) |
| `GET workspaces/{ws}` | `platform.workspaces.view` | Members also carry `last_active_at`; `invitations` lists the open ones (email, role, who invited, sent, ends; never the token), read inside the workspace |
| `GET workspaces/{ws}/audit?who=all\|staff\|team&action=&days=` | `platform.workspaces.view` | `WorkspaceAudit`: staff actions (platform audit log, never the request rows) and team actions (the workspace's audit log), merged, newest first, cursor-paged. Facts only: the reason (staff), the allow-listed `data_summary`, the network (a.b.\*.\*) |
| `GET workspaces/{ws}/support-access` | `platform.workspaces.view` | `SupportAccess::historyForStaff()`: now, the last 50 grants (who, mode, how it ended: `revoked` by the seller or `expired`) and the last 50 requests (`answered`, `expired`, `open`) |
| `GET workspaces/{ws}/timeline?group=` | `platform.workspaces.view` | Each event has a `group` (`setup`, `problem`, `team`, `staff`, `other`); `group` filters |
| `GET users?filter=unverified\|no_two_factor\|locked\|staff` | `platform.users.view` | Rows also have `locked`, `locked_until`, `staff_role`, `first_workspace` and `last_active_at`. `locked` = the sign-in lock (`users.sign_in_locked_until`, mirrored by Identity) or suspended |
| `POST users/{u}/unlock` | `platform.accounts.manage` + step-up | Ends the sign-in lock now (Identity's `unlockSignIn`); `result.was_locked`. Audited as `user.unlocked`. Same guard rails as the other account actions |
| `GET audit?step_up=&actions_only=&from=&to=` | `platform.audit.view` | Events recorded on a route behind `platform.step-up` carry `request.step_up = true` (`PlatformAudit::record`); a partial index keeps the filter cheap. Rows have `step_up` |
| `GET audit/export` | `platform.audit.view` + step-up | The same filters as CSV: at most 10,000 rows of at most 92 days (the last 30 by default), the network instead of the IP, the summary instead of the data, formula-looking cells quoted. Audited as `audit.exported` with its filters before the first row |
| `GET deletions/{id}/impact` | `platform.deletions.request` | What the deletion removes, counted now (members; conversations, orders, contacts, numbers, stores, invoices and open invoices from `admin_deletion_impact()` on the shard). 409 `deletion-closed` once it is cancelled or done |
| `GET staff` | `platform.staff.view` | Also `two_factor` and `last_active_at` (their newest audit row, on the per-staff index) |
| `GET staff/roles` | `platform.staff.view` | `StaffDirectory::roleMap()`: every permission of `PlatformRole::PERMISSIONS` and, per role, the gate's own answer |
| `GET health` | `platform.maintenance.manage` | `numbers`: each connected number's provider state (quality, tier, throughput, name and account status, when checked, the last check's error cut to 200 characters), the worst first, at most 200, from `admin_number_health()` on every shard; lab numbers left out. Each alert has a `cause`: `over_alert_line`, `over_warn_line`, `held` or `unreadable` |
| `GET status/incidents?kind=` | `platform.maintenance.manage` | `kind` filters; incidents carry `duration_seconds` and `ongoing` |
| `GET/POST whats-new`, `POST whats-new/{id}/withdraw` | `platform.maintenance.manage` (writes + step-up) | `WhatsNew`: release notes for sellers in Arabic and English (`new`, `improved`, `fixed`; a version; a path inside the app), from `published_at`; withdrawn ones stay listed here. Audited (`whats_new.published`, `whats_new.withdrawn`) |

**Public and seller routes:**
- `GET /v1/status/incidents?kind=` and `GET /v1/status/incidents/{id}` (no sign-in, the `status` limiter, cached 60 s):
  the 12-month history and one incident, the same staff-written text and states as `/v1/status`, with durations.
- `GET /v1/whats-new` (any signed-in user): the 30 newest published entries, `unread` per entry and `meta.unread`;
  `POST /v1/whats-new/seen` marks everything read (`platform_whats_new_reads`, one row per user). Empty until staff
  publish an entry, so there is no flag.

**Left out (smallest useful version):** "saved so far" per coupon use (it needs every invoice since), the reason text
behind a "needs a look" beyond its code (HQ writes the sentence from the code and the figures), and a live provider
call for number health (the stored state from the last check is shown).

## Control (A2: #423, #424)

Every action is a `POST` that needs a `reason` (3–500 characters) and a fresh authenticator code (`platform.step-up`).
Each one is written to the platform audit log with what changed. `AccountActions` does the orchestration; the change
itself is made by the owning module's Application class (`WorkspaceSuspensions`, `AccountAdministration`,
`DisconnectNumber`, `DisconnectStore`). These are the same code paths the seller's own buttons use.

| Route | Permission | Effect |
|---|---|---|
| `workspaces/{ws}/suspend`, `/reactivate` | `platform.accounts.suspend` | `workspaces.suspended_at`: workspace routes answer 423 `workspace-suspended` (the web app shows a banner), the provider fence refuses sends (non-retryable `workspace-suspended`), the confirmation tick skips it; inbound is still stored |
| `users/{u}/suspend`, `/reactivate` | `platform.accounts.suspend` | `users.suspended_at`, all tokens and sessions revoked; sign-in answers 403 `account-suspended` after a correct password only; staff sign-in refused too |
| `users/{u}/revoke-sessions` | `platform.accounts.manage` | deletes every Sanctum token and web session |
| `users/{u}/resend-verification` | `platform.accounts.manage` | queued; `sent: false` when already verified. Not your own account, staff only as the owner; 3 per target account per hour, whoever asks (429 `resend-throttled`, `Retry-After`) |
| `users/{u}/reset-two-factor` | `platform.accounts.manage` | only with `identity_checks.email_code` and `.whatsapp_code` both true ([runbook](../../../../docs/runbooks/two-factor-reset.md)); clears 2FA, signs out, emails a notice |
| `users/{u}/change-email` | `platform.accounts.manage` | new address unverified + verification link; the old address gets a notice; 422 if taken |
| `workspaces/{ws}/numbers/{id}/disconnect`, `/stores/{id}/disconnect` | `platform.accounts.manage` | the seller's disconnect, run inside the workspace (so another workspace's id is a 404) |

Guard rails: staff never act on their own account (409 `own-account`). Only the owner acts on another staff member's
account (403 `staff-account`). Suspension state is cached for 60 s in `App\Support\Workspaces\WorkspaceStatus`
and forgotten on change, and again after commit.

**Limit overrides (#424, [note](../../../../docs/architecture/notes/2026-12-limit-overrides.md)).** Per-account limits
over config `trik.limits.*`, one row per workspace or organization and key in `platform_limit_overrides` (catalog, no
row-level security, not mirrored on shards).

| Route | Permission | Effect |
|---|---|---|
| `GET workspaces/{ws}/limits`, `GET organizations/{org}/limits` | `platform.workspaces.view` | every key of the scope: effective value, default, ceiling, `source` (`override`, `plan` or `default`; `plan` names the subscription's plan for `broadcast_daily_cap` where billing is on), who set it, why, when |
| `PUT workspaces/{ws}/limits/{key}`, `PUT organizations/{org}/limits/{key}` | `platform.accounts.manage` + step-up | `{value: 0..1000000 \| null, reason}`; `null` clears the override. Audited as `limit.changed` (key, before, after, override before and after, ceiling, above_ceiling). No email to the seller |

| Key | Scope | Default / ceiling (env) | Enforced in |
|---|---|---|---|
| `max_workspaces_per_organization` | organization | 10 / 50 (`MAX_WORKSPACES_PER_ORGANIZATION`, `LIMIT_CEILING_WORKSPACES_PER_ORGANIZATION`) | `Workspaces\CreateWorkspace` (403 `workspace-limit`) |
| `max_open_invitations` | workspace | 100 / 500 (`MAX_OPEN_INVITATIONS`, `LIMIT_CEILING_OPEN_INVITATIONS`) | `Workspaces\Invitations` (403 `invitation-limit`) |
| `broadcast_daily_cap` | workspace | the plan's limit where billing is on (Billing, from the subscription's terms), else 50,000 / ceiling 100,000 (`BROADCAST_DAILY_CAP`, `LIMIT_CEILING_BROADCAST_DAILY_CAP`; the ceiling bounds overrides, not plans) | `WhatsApp\DailyBroadcastLimit` (sends since midnight in the workspace's time zone, under a per-workspace advisory lock; never above WhatsApp's tier when known). `SendBroadcast` refuses a broadcast over what is left (403 `broadcast-daily-cap`); campaigns send what fits and the rest in parts the next days (Campaigns README) |

- **Rules:** 0 turns the thing off. Lowering is always allowed, and lowering below what the account uses removes
  nothing. A value above the ceiling (and above the current one) also needs `platform.limits.above_ceiling`, which only
  the owner has (403 `limit-above-ceiling`). An unknown key, or a key of the other scope, is 404 `unknown-limit-key`.
- **Reading (`App\Support\Limits\AccountLimits`, bound to `PlatformAccountLimits`):** the subject's overrides are
  cached in Redis for 5 minutes under a generation (`limits:{scope}:{id}:{gen}`); every write bumps
  `limits:gen:{scope}:{id}` in its transaction and after commit, so every worker sees a change at once and a read that
  started before the commit can't put the old value back. Redis down: reported, and the catalog is read directly (never the config default).
  A write with Redis down fails (5xx) and changes nothing.

## System health (#425, ADR 0013 §8)

Everything here needs `platform.maintenance.manage` (admins and engineers). Every write also needs a reason and a
fresh code, and is audited.

| Route | What |
|---|---|
| `GET health` | `SystemHealth::snapshot()`, described below |
| `GET failed-jobs?job=&queue=` | `FailedJobs`: the job class, queue, workspace, attempts, and the exception's first line with digit runs and emails masked. Never the job's data. `job` is case-sensitive and searches the last 14 days, a cheap `strpos` on the payload's text first; a filtered list gives up after 5 s (`503 failed-jobs-filter-timeout`) |
| `POST failed-jobs/retry`, `/forget` | `ids` (job uuids, up to 100) + `reason`: `queue:retry` or the failer's `forget`. Answers with the ids that existed |
| `POST workspaces/{ws}/webhooks/replay` | `source` = `whatsapp`, `commerce` or `all` + `reason`: inside the workspace, parked deliveries (gave up after 5 attempts) get a full set of attempts again and the drain is woken (`WhatsApp\ReplayWebhookEvents`, `Commerce\ReplayStoreWebhooks`). Processed deliveries are never replayed |

The health snapshot:
- **Queues:** pending, delayed, reserved and the oldest pending job, for each queue the workers serve, plus the jobs
  that failed on each in the last 24 hours (counted up to 100,000: never a count over the whole table).
- **Failed-jobs watch** (`failed_jobs_watch`): the watch's last stored reading (below), `null` before its first run.
- **Alerts** (`alerts`): every other signal the watch keeps (below), as last stored, loudest first; failed jobs aside.
- **Scheduler:** the last run of each task, recorded by `ScheduleRecorder` from the scheduler's own events into
  `platform_schedule_runs`, with its next due time. A task is `overdue` when it is more than 2 minutes late.
- **Webhooks:** unprocessed deliveries, pending and parked, per source and provider, and the 20 workspaces with the most
  (`admin_webhook_backlog()`).
- **Postgres:** connections by state, `max_connections`, database size, and how long the longest active queries have run
  (`admin_pg_activity()`, never the query text). Slow queries come from `pg_stat_statements` when it is installed
  (`admin_slow_queries()`); otherwise `null`.
- **Redis** (`redis_instances`, #361): both roles. The queue instance (queues, sessions, locks, rate limits, idempotency)
  is `down` when unreadable and `degraded` without AOF, after a failed AOF write, with a policy other than `noeviction`,
  with evicted keys or at 90 % of its memory; it also carries the queues' backlog and oldest job. The cache instance is
  `down` when unreadable: losing its contents is fine, losing the server is not yet, because every workspace request
  reads the suspension state through it (`WorkspaceStatus`, until #514 falls back to the database). It is `degraded` at
  95 % (evicting is its job). The queue workers don't need it: their restart signal is on the durable store and pause
  polling is off (see `AppServiceProvider`). `shared` says both are one server. `redis` keeps the queue instance's old
  fields for older readers.
- **Disk:** the app's volume. **Centrifugo:** nodes and clients (`/api/info`, 2 s timeout).

Each part is `null` when it can't be read, so one broken dependency never hides the rest.

### Alerts: failed jobs piling up (`platform:watch`)

Design: [docs/architecture/notes/2026-12-failed-jobs-alert.md](../../../../docs/architecture/notes/2026-12-failed-jobs-alert.md).

**When it runs.** `FailedJobsWatch` runs every minute from the scheduler: on one server, in the background, without
overlapping, with its output in the container's log. It **never uses the queue**: an alert about the queue can't wait
in it.

**Two signals.** Each is a row in `platform_alerts` (catalog):

| Key | Measures | warn | alert | closes |
|---|---|---|---|---|
| `failed_jobs.rate` | failures in the last 5 minutes | 1 | 25 | under 10, an hour after the last notice at the earliest |
| `failed_jobs.total` | rows kept (a `pg_class` estimate, `TableStats`; while the statistics are unknown, e.g. after `TRUNCATE`, an empty heap is 0 and anything else a count that stops at the alert line) | — | 100,000 | under 80,000, same hold |

**Bounded reads.** Every read of `failed_jobs` is bounded, on `failed_jobs_failed_at_index`:
- the window's count per queue;
- the job class and workspace of its newest 1,000 failures, read from the payload's text, because a payload holding
  `\u0000` can't be cast to jsonb;
- `/v1/status`'s email signal: mail failures of the last hour, up to 10, through the partial index
  `failed_jobs_mail_failed_at_index` (its predicate is `FailedJobs::MAIL_SQL`), so other failures can't hide them.

System Lab failures (the lab queue, or a sandbox workspace) are counted and labelled.

**Notices.** `PlatformAlerts` moves the state by compare-and-set and sends:
- **opened:** when a key enters alert;
- **reminder:** every hour for the rate, every day for the total;
- **recovered:** when an alert that someone was told about closes.

**The hold (no flapping emails).** An alert someone was told about stays open for at least `reminder_minutes` (60)
after its last notice, for both keys. Under the recovery line during the hold: nothing closes and nothing is sent; a
re-cross is the same alert (no second "opened"). After the hold, still under the line: it closes with one "recovered".
So a rate that crosses and drops every few minutes emails each owner at most twice an hour (it was 20). The total uses
the same hour, not its daily reminder, so it doesn't stay open (and the alert URL failing) for a day after a clean-up.
An alert nobody was told about closes at once. The alert URL keeps its rhythm: `/fail` with each notice, the plain URL
after each run with no key in alert (so none during a hold). HQ sees it: `held` / `closes_after` (and `total_held` /
`total_closes_after`) say an alert is open only because of its hold, and the earliest time it may close.

`warn` tells nobody. A notice that no channel took is tried again the next minute.

**Channels** (`AlertChannels`, synchronous):
- **`PLATFORM_ALERT_URL`**, a healthchecks.io-style dead man's switch: the URL after each good run, `/fail` when an
  alert opens and with each reminder. Logged by exception class only, because the URL is a secret.
- **Email** to Trik's owner staff (`PlatformAlertNotice`, sent with `notifyNow()`). It names the newest error's exception class only (never its message, which can quote what a seller typed).

Thresholds are in `config/trik.php` (`alerts.failed_jobs`). Reads go through narrow
`SECURITY DEFINER` functions, because the api service has no owner credentials.

### Alerts: queues, webhooks, scheduler, backups, Redis (`OpsWatch`)

Runbook: [docs/runbooks/ops-alerts.md](../../../../docs/runbooks/ops-alerts.md).

`platform:watch` runs every source (`Application\Alerts\AlertSource`, listed by `AlertSources`) through `OpsWatch`,
then pings the alert URL only when no key of any source is in alert. Failed jobs (`FailedJobsWatch`) are one source.
A source gives its keys (from configuration, never a read), one reading per key (counts and names only), the rule
(`AlertLevel::forValue`: warn, alert and recovery lines), its hold and its reminder interval. `PlatformAlerts::check()`
does the rest, the same for every key (compare-and-set, hold, notices).

| Key | Read from | Bounded by |
|---|---|---|
| `queue.lag.<queue>` | Redis `LLEN` and `LINDEX 0` per queue (`SystemHealth::queueNames()`); a delayed job counts from when it was due, a retried one from the first run that saw it at the head | 2 commands per queue |
| `webhooks.backlog` | `admin_webhook_pending(cap)` on every shard (`ShardRouter::all`): pending deliveries counted up to the alert line, and the oldest | the partial `*_pending_idx` indexes, a 5 s statement timeout |
| `scheduler.overdue` | `platform_schedule_runs` (a few dozen rows), `trik.alerts.scheduler.critical_tasks` | |
| `backups.stale` | `backups.json` through `OperationsStatus::backups()`; no key where the status folder isn't mounted | a 256 KB file |
| `redis.memory.queue` / `.cache` | `INFO memory` of each role's server; one key when both roles share a server | |
| `secrets.tombstone_key` | Contacts' `TombstoneKeys::status()` (configuration only: `TOMBSTONE_KEY` missing or under 32 bytes, a short `TOMBSTONE_PREVIOUS_KEYS` entry); production only; alert at once, no hold; **not in HQ's `alerts[]`** until the admin app knows the family (email and alert URL only) | no read |

**Unknown.** A source whose `read()` throws (or `SourceUnreadable`: `maxmemory` 0, no `backups.json`) is unknown for
the run: `PlatformAlerts::unknown()` stores `{"unknown": true, "error": <class>, "reason": …}` and moves nothing, so an
open alert stays open without reminders, and nothing is sent. Logged once, when it stops being readable. Only the
exception's class and our own reason are logged or stored (a driver's message can hold a host).

**HQ.** `PlatformAlerts::snapshot()` (`alerts[]` in `/admin/health`): each current key with `family`, `subject`,
`state` (`ok`, `warn`, `alert`, or `unknown`; an open alert stays `alert` while unreadable, with `readable` false),
`reason`, `since`, `checked_at`, `stale`, `notified_at`, `held`, `closes_after` and the source's `reading`.

**Email** (`PlatformAlertNotice`): per family, an English and an Arabic headline, then counts, ages and queue, task or
Redis role names. Thresholds: `config/trik.php`, `alerts.*`.

## Support access and internal notes (A3: #428, #429, ADR 0013 §6.1)

**The seller's consent** (`SupportAccess`). Routes are under `/v1/workspace/support-access` and need
`workspace.members.manage` (owners and admins):
- `GET` returns the active grant and the last 10.
- `POST {mode: view|act, duration: 1h|24h|7d, request?}` (idempotency key required) grants access and replaces any
  open grant.
- `DELETE` revokes it at once.
- `GET requests/{token}` returns what a request link asks for.

**The tables.** Both have row-level security:
- `support_access_grants`: at most one open grant per workspace; it ends by itself at `expires_at`.
- `support_access_requests`: a link from Trik support. Only the token's SHA-256 is stored. It works once, for 48 hours,
  in its own workspace (410 `support-request-expired` otherwise).

Every grant, revoke and request is in the **workspace's own audit log** (`support_access.*`).

**Trik HQ** (`platform.support.session`): `POST admin/workspaces/{ws}/support-access/request` returns
`{mode, duration, message, reason}` and the link to copy into WhatsApp or email
(`{FRONTEND_URL}/settings/team?workspace=…&support_request=…`). The seller sees the staff member's first name and the
message. The workspace detail shows `support_access`: the active grant and any pending request.

This records consent only. **Support sessions** that use it (view-only impersonation, then "view and act" with the
deny-list) are A4, after the penetration test.

**Internal notes** (`Notes`, `platform_notes`, `platform.notes.write` for support, admins, engineers and the owner):
`GET/POST admin/notes?subject_type=workspace|user&subject_id=`. Reading a subject's notes also needs the right to see
that subject. Notes are staff only and never reach sellers. They are append-only: a correction is a new note. Each one
is audited with its subject, never its text.

**The privacy policy (1.2) and terms (1.1, #430)** describe this:
- support sees account details without permission, and content only with the seller's grant;
- a legal or security emergency (break-glass, A4) is recorded, and the seller is told unless the law forbids it.

## The status page's data (#440, ADR 0014 §5)

`GET /v1/status` is **public**: no sign-in, a 60/min limiter per IP, cached 30 s (`Cache-Control: public, max-age=30`).
The status Worker (#441) reads it every minute. It returns the state of each of 8 components (`website`, `web_app`,
`api`, `whatsapp_receiving`, `whatsapp_sending`, `store_sync`, `realtime`, `email`): `operational`, `maintenance`,
`degraded` or `outage`. It also returns an overall state, and the incidents that are open or were resolved in the last
14 days. **States and staff-written text only: never errors, hostnames, emails or numbers.**

`StatusPage::computed()` reads the signals from `status_signals()`, which **excludes lab workspaces**:

| Component | degraded | outage |
|---|---|---|
| WhatsApp receiving | the oldest waiting delivery is 2 min old, or > 20 deliveries parked in an hour | 10 min |
| WhatsApp sending | ≥ 10% of the last 15 minutes' sends failed (from 20 sends), or a send stuck in `queued` for 5 min | ≥ 50% failed |
| Store sync | the oldest waiting delivery is 5 min old, or > 20 parked in an hour | 30 min |
| Email | a queued mail failed in the last hour | ≥ 10 failed |
| Real time | — | Centrifugo doesn't answer (when it is set up) |
| (queue lag) | the oldest job on `default` has waited 5 min: receiving, sending, store sync and email | 15 min |

The website, the web app and the API itself are reported operational by the server. The Worker's own probes decide them.

**Incidents and maintenance** (`platform_status_incidents` and `_updates`, `platform.maintenance.manage`, a fresh code,
audited): `GET/POST admin/status/incidents` and `POST admin/status/incidents/{id}/updates`.
- An incident goes investigating → identified → monitoring → resolved. Planned maintenance goes scheduled →
  in_progress → completed, and needs a window. Each update is in Arabic and English.
- An open incident's impact can only make its components look worse: minor shows degraded, major or critical shows an
  outage.
- Running maintenance (in progress, or scheduled and inside its window) shows its components as `maintenance`.
- Who wrote an update stays in Trik HQ: it is never public.

## The marketing site's visits (#177)

Which reel or post brings people from trik.chat to its WhatsApp button, without a cookie, an id or another company's
script, so the site needs no consent banner. **Keep it so:** `platform_site_visits` holds three totals per Cairo day and
source and no other column (a test checks); the site's privacy page says exactly this.

- **`POST /v1/site/events`** (public): `{event: visit | page | whatsapp, source: "reel1" | null}`. The site sends it to its own
  address and the edge passes that one path here (`infra/edge/Caddyfile`), so its CSP and our CORS stay as they are.
  - JSON only (415 otherwise), by the type itself: a form or `text/plain; x=/json` needs no preflight, and any site could send
    one from its visitors' browsers.
  - 204 whether it counted or not. Not counted: programs by their user agent, and `DNT: 1` or `Sec-GPC: 1`.
  - Its own limits, 120 a minute per address and 3,000 for everybody, not the app-wide one that signing in shares:
    mobile networks put many people behind one address. The limiter's key is a hash that lives a minute in Redis.
  - `SiteVisits::SOURCE` is the form of a name; `packages/contracts/site-source-names.json` holds the site, HQ and the API to
    the same one. After `SOURCES_A_DAY` (100) names in a day, new ones are counted together as `*`; a name counted in
    the last 30 days keeps its own row, so a stranger's made-up names can hide a link only on its first day.
- **`GET /v1/admin/site-visits?days=7|30`** (`platform.workspaces.view`): per source, most visits first. HQ › Reels and posts.
- **What it can't promise:** anybody can post events, so a stranger can add to the numbers or use up a day's new names. They are
  for choosing between reels, not for paying anyone.

## Announcements and maintenance mode (#434, ADR 0013 §8)

`platform.maintenance.manage`. Writes need a reason and a fresh code, and are audited.

- **Announcements** (`Announcements`, table `platform_announcements`): `GET/POST announcements`, `POST announcements/{id}/end`.
  Each has a tone (`info`, `warning` or `incident`), Arabic and English text (500 characters), and an audience: everyone,
  or `workspace_ids`. It runs from `starts_at` (default now) to `ends_at` (default until ended). Ending one that hasn't
  started yet means it never shows.
- **Sellers** call `GET /v1/announcements` (any signed-in user). It returns what is running now for everyone or for one
  of their workspaces, never which other workspaces one targets. Incidents come first, at most 5. It also returns
  `maintenance` when the mode is on. The web app shows them above the page: incidents can't be dismissed, the rest can
  (per announcement, in the browser).
- **Maintenance mode** (`GET/PUT maintenance`, one row in `platform_maintenance`, read through
  `App\Support\Maintenance\Maintenance` with a 10 s cache): while it's on, `ReadOnlyDuringMaintenance` (first in the
  `api` group) answers **503 `maintenance`** to app writes. The problem carries `message: {ar, en}`, and the web app
  shows the banner at once. These keep working: reads, `/v1/admin`, signing in and out and the two-step challenge, the marketing site's count, the
  real-time token, and **webhooks**. Webhooks only store raw deliveries, and refusing them would delay customers'
  messages. For a full freeze (a restore), stop the workers as the runbook says. If the flag can't be read, the app
  stays writable (it fails open).

## Backups and releases (#426, ADR 0013 §8)

`GET operations` (`platform.maintenance.manage`) shows `OperationsStatus::snapshot()`. The data comes from status files
that the server's own scripts write into `infra/production/status/`, mounted read-only at `/var/trik/status`
(`trik.ops.status_dir`):

| File | Written by | Holds |
|---|---|---|
| `backups.json` | `backup.sh check`, every 5 minutes | ok, problems, WAL archive lag and failures, and per repository the count plus the last full and differential backup (when, how long, sizes) |
| `drill.json` | `backup.sh drill N`, monthly per repository | the last drill of each repository: when, how long, and whether it worked |
| `release.json` | `deploy.sh` | the live and previous tag, and the last 30 deploys: tag, from, outcome, duration, migrations run |

Only known fields pass, typed and pattern-checked (tags, migration names): nothing else in those files reaches a
response. Flags: `stale` when the last check is older than 15 minutes, and `due` when a repository has no drill within
the cadence (`trik.ops.drill_every_days` + `drill_grace_days`, 30 + 5 days). `release.running` is the image tag the API
container runs (`APP_RELEASE`), so a mismatch with `live` shows.

Restore drills (#352) come one row per repository (`drills`): the repositories `backups.json` lists (before the first
check, the ones drilled), each with its last drill. A repository never drilled (an off-site repo2 just configured) shows
as due; a drill of a repository no longer configured is dropped. `drill.json` is read in both shapes, because the script
and the API aren't deployed at the same instant: `{"drills": [{"repo": 1, "at": "<ISO 8601 UTC>", "seconds": 12.3,
"ok": true}, …]}` and the older flat `{"at": <epoch>, "repo": 1, "seconds": 41, "ok": true}`. An entry without a
repository or a readable time is skipped; a missing, malformed or oversized file reads as "never drilled", never an
error. The flat `drill` field (the most recent drill of any repository) stays for older HQ builds; it is deprecated.

## Deleting a workspace (#427, ADR 0013 §5)

The one irreversible action, behind four eyes and a delay (`WorkspaceDeletions`):

1. **Request** (`POST workspaces/{ws}/deletion`, `platform.deletions.request`, admins and owners): a reason, plus the
   workspace's name typed back. One open request per workspace (409 `deletion-open`). Trik's owner staff are emailed.
   Nothing changes for the seller yet.
2. **Approve** (`POST deletions/{id}/approve`, `platform.deletions.approve`, owners only): never your own request
   (409 `four-eyes`). The workspace is suspended now, its owners are emailed the date, and `run_after` is 24 hours later.
   The owners' emails are kept on the request, because the members go with the workspace.
3. **Cancel** (`POST deletions/{id}/cancel`, a reason) any time before it runs. It lifts the suspension the deletion
   added, but keeps one that was already there.
4. **Run:** `platform:run-deletions` (every five minutes, one server) calls `Workspaces\DeleteWorkspace`, which runs
   one `delete from workspaces` on the owner connection. Every tenant table cascades from `workspaces`, and
   `DeletionTest` fails if a new table forgets to. Users stay (they may be in other workspaces). The platform audit log
   and the request row stay as the record. The seller and Trik's owners are emailed. Backups age the data out within
   about 5 weeks (privacy policy).

`GET deletions?status=open|requested|scheduled|cancelled|done` lists requests. The workspace detail carries its open
`deletion`. Audited: `workspace.deletion_requested`, `_approved`, `_cancelled`, and `workspace.deleted` (actor `system`).

With a single owner on the staff, an admin asks and the owner approves. The owner's own request would need a second owner.

## System Lab (`/v1/admin/lab`, ADR 0014)

Synthetic webhooks through the **real** public intake, followed through the pipeline. Needs `platform.lab.run`
(admin, engineer, owner).

- **Lab environment.** A sandbox workspace (`workspaces.sandbox`) owned by the staff member, in their "Trik Lab"
  organization, so they can open it in the seller app. It comes with:
  - a lab WhatsApp number (provider `lab`);
  - a lab Shopify store (`trik-lab-<12 hex>.myshopify.com`) and a lab EasyOrders store;
  - confirmation turned on, with the lab provider's approved template;
  - every feature on.

  Deleting one deletes the workspace (step-up).
- **The fence.** Lab numbers and stores never call the outside world:
  - the `lab` provider sends nothing, and works only in sandbox workspaces; real providers are refused there;
  - lab write-backs are recorded (`LabStores::writeBacks`), never queued;
  - the Shopify client refuses `trik-lab-*` shops;
  - the EasyOrders client answers lab stores' order fetch from what the Lab sent, and refuses anything else;
  - Shopify's lab secret (`SHOPIFY_LAB_SECRET`, or derived from `APP_KEY`) is accepted only for lab shops of sandbox
    workspaces. Set it in production: derived, it changes with an APP_KEY rotation (while the old key is in
    `APP_PREVIOUS_KEYS`, the one derived from it is still accepted). Lab numbers' webhook secrets are random, stored
    encrypted in their credentials, and re-encrypted by `trik:keys:reencrypt` like any number's.
- **Lab state** that outlives a request (the EasyOrders orders the Lab sent, recorded write-backs, templates created
  on lab numbers) is on the durable store (`Durable::store()`, the never-evicting queue instance, #361), so a cache
  eviction or restart never fails a Lab check. It is small: one order per scenario run, 200 write-backs per workspace.
- **Scenarios** (`LabScenario`):
  - WhatsApp messages and statuses, in the Cloud API envelope (Meta, 360dialog, most BSPs);
  - Shopify orders created, updated or cancelled, and a privacy request;
  - EasyOrders orders created, and status changes.
- **Runs.** `POST /lab/runs` builds the delivery and stores it **without secrets**. `RunLabScenario` (queued) signs it
  like the sender would and sends it to `LAB_TARGET` (default `APP_URL`). `GET /lab/runs/{id}` traces it (`LabTracer`):
  accepted → stored → processed → message and conversation, status, or order. It passes when every step is done, and
  fails on a failed step or after 60 s.
- **Checks: "Check the full system"** (`POST /lab/checks`, #438). Six journeys (`LabJourney`) run in order in one environment:
  - a COD order confirmed, from Shopify and from EasyOrders: order → template sent → delivered → read → Confirm → confirmed → write-back recorded;
  - the customer asks to change the order → escalated;
  - no answer → reminders → escalated;
  - inbox messages;
  - store updates, cancellation and privacy.

  Each step sends a scenario (a normal traced run, linked by `check_id`), waits for its effect (`LAB_STEP_TIMEOUT`, 45 s), or moves the lab workspace's confirmation clock forward (`Confirmation\LabSetup::fastForward`, sandbox only). `AdvanceLabCheck` never sleeps on a worker: it advances as far as it can, then dispatches itself again a second later. One check runs at a time per environment.
- **Load runs** (`POST /lab/loads`, #439). Synthetic deliveries at a rate (≤ 500/s) for a time (≤ 300 s), in a mix (customer messages, statuses, store orders), signed like the real senders.
  - **Who:** it needs `platform.lab.run` and `platform.maintenance.manage`, plus step-up.
  - **How it runs:** `DriveLabLoad` drives it in 20 s slices from the **lab queue**, sending each second's deliveries at once (`Http::pool`) to `LAB_LOAD_TARGET`.
  - **What it measures, per second:** sent, accepted, rejected, intake p50/p95/p99, the lab backlog and the real backlog. Then it follows the backlog until it's empty, for the queue's drain speed.
  - **Honest numbers:** the summary reports the rate **achieved**, not the one asked, and says when the driver fell behind.
  - **When it stops by itself:** more than 1% rejected over 10 s, a real (non-lab) backlog over 500, or a manual stop. One load run runs at a time.
- **The lab queue.** Every Lab job (single runs, checks, load runs) goes to `LAB_QUEUE`. Production sets `lab` and runs the `lab-worker` service, so the Lab never takes a worker from real sellers or skews what it measures. The default, `default`, keeps it working with a single worker.
- **Coming:** fault injection (L4), a check after each release (L5), the status page (S1, S2).

## Public API (Application layer)

| Contract | Purpose |
|---|---|
| `StaffDirectory` | Role of a user; grant, revoke, list (grant and revoke: console only); owner staff's emails (`ownerEmails`) |
| `PlatformAlerts` | Operational alert state (`platform_alerts`): `check()`, `unknown()`, the failed-jobs watch's snapshot and every other key's (`snapshot()`) for HQ |
| `Alerts\OpsWatch` / `Alerts\AlertSource` | One run of `platform:watch` over every source; the contract a new source implements |
| `StaffContext` | The staff member behind the current admin request (scoped per request) |
| `PlatformAudit` | Record an audit event; `dataSummary()` for display |
| `SecurityChanges` | One user's security changes (#515): records password resets, the latest of each, the per-user page |

It uses Identity only through `Identity\Application\StaffCredentials` (password, code, scoped token, profile).

## Migration names: a known shared prefix

Several migrations share a timestamp prefix (one review flagged this pair, which shares `2026_12_27_000100`): `database/migrations/2026_12_27_000100_create_events_outbox.php`
(the app-level outbox, #29) and `modules/Automations/database/migrations/2026_12_27_000100_create_automations_tables.php`.
Laravel orders migrations by file name, so the full names still sort (`create_automations…` before `create_events…`)
and each runs once: nothing breaks. They are **not** renamed: the `migrations` table records them by name in
production, so a rename would run a table's creation again. Use the prefix range you were given for new migrations
(e.g. `2026_12_31_0012xx`), and check for a clash before adding one:
`ls apps/api/database/migrations apps/api/modules/*/database/migrations | grep -o '^[0-9_]\{17\}' | sort | uniq -d`.

**"What is safe" on an incident (C11).** `safe_ar` and `safe_en` (both or neither, 3–500 characters) when an incident is opened
or updated; shown as `safe: {ar, en}` in HQ and on `/v1/status` and `/v1/status/incidents`. An update that doesn't name them leaves
them; null in both clears them.
