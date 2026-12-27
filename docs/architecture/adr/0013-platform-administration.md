# ADR 0013: Platform administration (superadmin): viewing, control, support, impersonation and maintenance

- **Status:** Accepted
- **Date:** 2026-11-29
- **Related:** ADR 0012 (organizations), #36 (2FA), #352 (backups), #175 (privacy policy), #330 (WhatsApp onboarding), epic `epic-platform-admin`

## Context

Trik is live with pilot sellers coming. Operating it today means working on the server by hand:

- **Feature rollout:** turning on Shopify or the risk score for a pilot means editing `FEATURE_*` values and re-running Ansible.
- **Support:** answering "why didn't my customer get the confirmation?" means a database shell.
- **Blocking abuse:** there's no way to stop a spammer's workspace short of SQL.
- **Visibility:** there's no overview of sign-ups, numbers, failures or backups.

A platform admin area fixes this. It is also **the most dangerous part of Trik**. It is the one place built to cross the tenant boundary that everything else enforces (RLS, `trik_app`, ADR 0012). It can read customers' customers' data, and it can act as a seller. One stolen admin account would be a breach of every workspace.

So this ADR decides **what platform staff may see and do, how each power is gated, and how every use is recorded.** It covers five areas: viewing, control, support, impersonation and maintenance.

## Decision

### 1. Principles

1. **Least data by default.** Staff see metadata (counts, settings, statuses, error codes) without asking anyone. Customer content (messages, names, addresses, order lines) is seen **only inside a consented, time-limited support session** (§6). The privacy policy (#175) must say so before §6 ships.
2. **Every power is a separate permission**, given by a platform role. Nobody gets "all" except the platform owner.
3. **Every admin request is audited.** Reads and writes, with who, what, which tenant, why, IP and user agent, in an append-only log the app role cannot change.
4. **Defence in depth on access:**
   - **Hidden from the internet:** a separate host behind Cloudflare Access;
   - **Strong sign-in:** two-step sign-in is mandatory;
   - **Recent re-authentication** for anything that changes data or shows content;
   - **Short sessions.**
5. **No web path creates admins.** Granting is a server command, so a web vulnerability can't mint a superadmin.
6. **Admin code never weakens tenancy for everyone else.** Cross-tenant reads go through a dedicated, read-mostly path (§4). The `trik_app` role and RLS stay as they are.

### 2. Who is staff: platform roles and permissions

`platform_admins` (user_id, role, granted_by, granted_at, revoked_at, note) is a registry table with no RLS. A staff member is an ordinary Trik user with a row here.

| Role | For | Gets |
|---|---|---|
| **owner** | the founder | everything, including break-glass (§6.4) and managing staff |
| **admin** | operations | viewing, control (§5), maintenance (§8) |
| **support** | support agents | viewing, diagnostics, internal notes, support sessions **with a grant** (§6) |
| **engineer** | on-call | viewing, maintenance (§8). No customer content, no impersonation |
| **finance** | billing | viewing, plans, invoices, credits (when billing exists) |

Permissions form their own `platform.*` catalogue, like the workspace and organization catalogues:
- `platform.workspaces.view`, `platform.users.view`, `platform.users.audit` (one user's security changes, for support: #515), `platform.diagnostics.view`, `platform.flags.manage`;
- `platform.accounts.suspend`, `platform.support.session`, `platform.support.break_glass`;
- `platform.maintenance.manage`, `platform.staff.manage`, `platform.audit.view`, `platform.billing.manage`.

Each route declares its permission (`can:platform.…`). `OpenApiCoverageTest` checks them like every other route.

**Granting:**
- `php artisan trik:staff grant <email> <role> --note="…"`, plus `revoke` and `list`, run on the server as `deploy`.
- The command refuses users without two-step sign-in.
- Granting and revoking are audited, and the owner is emailed.

A quarterly **access review** (runbook) lists staff and their last activity.

### 3. Getting in: the admin host and its guards

1. **Host:**
   - The admin UI is served at `admin.trik.chat` (a separate build of the web app's admin layer), with its API under `api.trik.chat/v1/admin/*`.
   - The admin host sits behind **Cloudflare Access** (Zero Trust, free up to 50 users): only listed staff emails reach even the login page.
   - The API checks the Cloudflare Access JWT header on `/v1/admin/*` in addition to its own auth, so a request that skips Cloudflare is refused.
2. **Auth:**
   - Normal Trik sign-in, and the user must be in `platform_admins` (not revoked) with **two-step sign-in on**.
   - Admin sessions are separate from the user's normal session (their own cookie name), idle timeout **30 minutes**, absolute **8 hours**.
3. **Step-up:** actions marked *sensitive* (all control actions, starting a support session, content views) need a code from the authenticator **within the last 10 minutes** (`X-Trik-Step-Up`). Otherwise the API answers 401 `step-up-required` and the UI asks for a code.
4. **Not found, not forbidden:** to a non-staff user, `/v1/admin/*` answers **404**, so its existence isn't advertised.
5. **Rate limits:** per staff member and per action. Bulk exports are capped.

### 4. Reading across tenants

Admin reads need data from many workspaces. Two mechanisms, both server-side only.

- **Metadata views:**
  - A small set of **SQL views/functions owned by `trik_owner`**, with `SECURITY DEFINER` and returning metadata only (counts, statuses, timestamps, ids, names of workspaces and users, never message bodies or customer fields).
  - Granted to `trik_app`, but called only from the Platform module behind `platform.*` permissions.
  - Examples: `admin_workspace_summary()`, `admin_signups(day)`, `admin_number_health()`.
  - The same pattern as the webhook routing functions, and as narrow.
- **Content:** never through admin endpoints. Content is only seen as the seller sees it, inside a support session (§6). There it goes through the normal app code, RLS and the session's restrictions.

Phone numbers in diagnostics are **masked** (`+20 10•• ••• 678`) unless inside a support session.

### 5. Viewing and control

**Viewing** (support and above):

| Screen | Shows |
|---|---|
| **Overview** | Sign-ups per day, active workspaces (7/30 days), numbers and stores connected, orders and confirmations per day, messages sent and failed, queue depth, failed jobs, backup age, release |
| **Workspaces / organizations** | Search by name, id, owner email or number. Plan, feature flags, members (names and roles), numbers (status, quality, template statuses), stores (status, last webhook, backfill), setup checklist state, last activity, suspension, internal notes |
| **Users** | Search by email or id. Verified, 2FA on, workspaces and roles, last sign-in, active sessions (device, IP country), lockouts |
| **Account timeline** | Signed up, connected a number, template approved or rejected, store connected, first order, first confirmation, errors (from audit logs and events) |
| **Diagnostics** | Per number: recent sends with status and Meta error codes (no text, masked recipient), webhook last received, quality rating. Per store: last webhook, sync errors, write-back failures. Per workspace: confirmation runs by outcome |

**Control** (admin and above; each action is sensitive, needs a reason, and is audited):

| Action | Effect |
|---|---|
| **Feature flags per workspace** | Replaces `FEATURE_*` env values. `trik.features.*` stays the default, and a `workspace_features` table overrides it per workspace (cached, invalidated on change). The `feature:` middleware reads both. No more Ansible to turn on a pilot |
| **Limits** | Workspaces per organization, invitations, broadcast caps: per-account overrides |
| **Suspend / reactivate a workspace** | Workspace routes answer 423 `workspace-suspended`. Outbound sending, confirmations and campaigns stop. **Inbound is still stored** (nothing is lost). Members see a banner with how to reach support |
| **Suspend / reactivate a user** | Sessions and tokens revoked, sign-in refused with `account-suspended` |
| **Revoke sessions**, **resend verification**, **reset two-step sign-in** | The last one is only after identity checks in the runbook, and emails the user |
| **Force-disconnect** a WhatsApp number or store | The same code paths as the seller's own disconnect |
| **Change an account's email** | Verification is sent to the new address, and the old one is notified |
| **Privacy requests** | See and fulfil exports and erasures (Compliance module), with the same audit |

Destructive, irreversible actions (deleting a workspace and its data) need **two staff** (one requests, an owner approves) and wait 24 hours.

### 6. Support sessions and impersonation

The goal: support can see exactly what the seller sees, to help them, **without ever having silent access to customer data.**

**6.1 Support access grants (consent).**
- A workspace owner or admin turns on **"Let Trik support see this workspace"** in Settings → Team.
- They choose a duration (1 hour, 24 hours, 7 days; default 24 hours) and a mode (**view only**, default, or **view and act**).
- That creates a `support_access_grants` row (workspace, granted_by, mode, expires_at, revoked_at).
- The grant is shown in the workspace with a **Revoke** button, and in the workspace audit log.
- Support can ask for one from the admin UI: the seller gets a WhatsApp or email message with a link that opens the grant screen.

**6.2 Starting a session.**
- Requires `platform.support.session`, an active grant, a **reason** (free text plus the ticket or chat reference), and step-up.
- It creates an `impersonation_sessions` row: staff, workspace, the user whose view is shown (by default the grant's owner), grant, mode, reason, started_at, expires_at (at most **60 minutes**, never past the grant), ended_at.
- The API issues a **separate, short-lived credential** for this session, not the user's token: a session cookie scoped to the app, carrying the impersonation id. Requests are authenticated as the user, **with the impersonation attached to every request.**

**6.3 What a session can and can't do.**
- **View only:** every write (non-GET) is refused with 403 `support-session-read-only`, except marking a conversation read, which is not even allowed.
- **View and act:** writes are allowed **except a deny-list that applies in every mode:**
  - changing the password, email or two-step sign-in;
  - creating or revoking API tokens and sessions;
  - inviting or removing people, and changing roles;
  - billing and plan changes;
  - deleting anything workspace-wide;
  - connecting or disconnecting numbers and stores;
  - privacy exports;
  - granting support access.
- **Everything is audited twice:** in the platform audit log, and in the workspace audit log as **"Trik support (Name) on behalf of …"**. Messages sent in a session are labelled the same way in the inbox.
- **The UI shows it constantly:** a persistent banner ("Trik support is viewing as Mona — view only — 42 min left — End session"), a different shell colour, and a timer. The session ends on expiry, on End, on grant revoke, or when the staff member's own admin session ends.
- **The seller is told:** an email or in-app notice when a session starts, and a summary when it ends (duration, mode, actions taken). The workspace audit log lists every session.

**6.4 Break-glass (no grant).** For abuse, legal or security emergencies only:
- **Who:** `platform.support.break_glass` (owner only).
- **Conditions:** a mandatory reason, view-only, 30 minutes.
- **Notifications:** another owner is alerted at once.
- **The customer is notified** unless the law forbids it.
- **Reviewed** in the next access review.

**6.5 Never.** Staff never sign in with a user's password, never see passwords, 2FA secrets, tokens or provider credentials (all encrypted, and never returned by any endpoint). They never impersonate another staff member.

### 7. The platform audit log

`platform_audit_events` records:

| Field | Why |
|---|---|
| id, at, staff_id | Who and when |
| action (`workspace.viewed`, `flags.changed`, `support.session.started`…) | What |
| target_type and target_id | On what |
| workspace_id and organization_id | Which tenant |
| impersonation_id | Inside which support session |
| reason | Why |
| request | Method, path, status, IP, user agent, Cloudflare Access identity |
| data | Before and after for changes. Never secrets or content |

- **Stored:** partitioned monthly, kept 2 years.
- **Append-only:** `trik_app` has `insert` only (no update or delete), and the owner connection prunes old partitions.
- **Written in the same transaction** as the action it records. Reads are recorded too: one row per screen view. An open screen that reads the state of the machines again by itself (Health, Operations) is one view: a row per session, address and browser every 15 minutes, which the server decides (`AuditAdminRequest`).
- **Visible in the admin UI** (`platform.audit.view`), with filters by staff, tenant and action.
- **Alerts:** a support session start, break-glass, a staff change, a 2FA reset and a workspace deletion notify the owner (email now, Slack later).

### 8. Maintenance

The admin and engineer roles get:

| Screen | Shows / does |
|---|---|
| **System health** | Queue depth per queue, oldest job age, failed jobs (list, payload **without** secrets, retry or forget, single or bulk). Scheduler last run per task. Webhook backlog per provider and workspace (pending deliveries, oldest). Centrifugo connected clients. Postgres connections, database size, slow queries (log summary). Redis memory. Disk |
| **Backups** | pgBackRest info and `backup.sh check` status (#352): last full and differential per repository, WAL lag, last restore drill and its time |
| **Release** | The live tag, the previous one, deploy history (from `deploy.sh`'s log), migrations run |
| **Announcements** | A banner in the app for all users, or for some workspaces (planned maintenance, incidents), in Arabic and English, with start and end |
| **Maintenance mode** | Read-only mode for the app (writes answer 503 with a message) during risky operations. Admin routes keep working |

Retrying a failed job or replaying webhook deliveries is a control action: audited, with a reason. Anything shell-level (restores, migrations, rollbacks) stays in the runbooks, done on the server.

### 9. Where it lives in the code

- **API:** a new module **`Platform`** (`modules/Platform`):
  - Domain: `PlatformRole`, permission catalogue;
  - Application: `StaffDirectory`, `PlatformAudit`, `WorkspaceFeatures`, `Suspensions`, `SupportGrants`, `SupportSessions`, `Diagnostics`;
  - Infrastructure: models, the definer functions;
  - Http: `/v1/admin/*` routes, middleware `platform` (staff, 2FA, Cloudflare Access JWT, admin session), `step-up`, and `support-session` (applies the impersonation rules on **every** app route).
  - Other modules expose read-only `Application` readers for diagnostics (WhatsApp number health, store sync status). The Platform module never touches their `Infrastructure`, as the architecture tests enforce.
- **Web:** a separate Nuxt app or layer **`apps/admin`** built from the same UI layer, deployed to `admin.trik.chat` (edge site plus Cloudflare Access). The seller app gains only the support-access grant screen and the support-session banner.
- **Tenancy:** a support session runs **inside** the workspace via the normal `TenantContext`, so RLS still applies. Cross-tenant metadata comes only from §4's functions.

### 10. Security testing (before each phase ships)

- **The probe script gains an admin section:**
  - a non-staff user gets 404 on every `/v1/admin/*` route;
  - staff without 2FA are refused;
  - sensitive actions need step-up;
  - a request without the Cloudflare Access header is refused;
  - a support session without a grant is refused, and an expired or revoked grant ends the session;
  - **the deny-list holds in "view and act"** (password, email, 2FA, tokens, invites, billing, numbers, exports);
  - view-only refuses every write;
  - a session can't reach a second workspace;
  - every admin action leaves exactly one audit row.
- **Architecture tests:** Platform never uses other modules' Infrastructure, and no admin endpoint returns encrypted columns.
- **An external penetration test** of the admin area before break-glass and "view and act" are turned on (#182).

## Phases

| Phase | Scope | Needs |
|---|---|---|
| **A0 · Foundations** | `platform_admins` and the CLI, the Platform module, `platform` middleware (staff + 2FA + 404), the admin session, step-up, the platform audit log, `admin.trik.chat` behind Cloudflare Access, the admin shell UI | #410 (2FA) |
| **A1 · Viewing** | Overview, workspaces and organizations, users, account timeline, diagnostics (metadata and masked) | A0 |
| **A2 · Control** | Feature flags in the database, suspend and reactivate, revoke sessions, resend verification, 2FA reset, force-disconnect, email change, limits | A1 |
| **A3 · Support** | Internal notes, support access grants (seller screen + request link), privacy-request handling from admin, **privacy policy update** | A2, #175 |
| **A4 · Impersonation** | View-only support sessions (banner, timer, notices, dual audit); then "view and act" with the deny-list; break-glass | A3, penetration test |
| **A5 · Maintenance** | System health, failed jobs and webhook replay, backups status, release info, announcements, maintenance mode | A0 (independent of A1–A4) |

A0 + A1 + A2 are what pilots need: you can turn features on, see who is stuck, and stop abuse without a shell. A3–A4 make support safe at scale. A5 replaces most `ssh` sessions.

## Consequences

**Easier:**
- Pilots get turned on from a screen.
- Support answers "what happened?" from diagnostics, without customer data.
- Abuse is stopped in seconds.
- Every staff action is accountable.

**Harder:**
- A second web app and host to keep up.
- More security surface, which needs the probe additions and a penetration test.
- The privacy policy must change before content access ships.
- Feature flags move from env to the database (a migration, with config as the fallback default, so it's safe to roll back).

**Rejected:**
- An `is_admin` flag on `users`: one column away from escalation, and no roles.
- Admin pages inside the seller app with the same session: too close to a CSRF or XSS in seller pages.
- Sign-in as the user with a magic token: no read-only mode, no deny-list, no dual audit.
- A third-party admin panel (Nova, Filament) talking to the database directly: it would bypass RLS and the module boundaries.
