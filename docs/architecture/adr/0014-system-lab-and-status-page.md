# ADR 0014: System Lab (synthetic webhooks, end-to-end checks, load) and the public status page

- **Status:** Accepted
- **Date:** 2026-11-29
- **Related:** ADR 0013 (platform administration), ADR 0009 (BSP first), #414 (admin epic), `tests/load/webhook-intake.js`

## Context

Trik receives its real work as webhooks:
- **WhatsApp messages and statuses:** from 360dialog, Meta Cloud, or another BSP such as BEON;
- **orders:** from Shopify and EasyOrders.

Today the only way to see the whole pipeline work is a real integration: a Meta app, a BSP contract, a Shopify partner app, a seller's store. None of those exist yet for pilots. Even once they do, nobody should have to wait for a real customer message to find out the inbox, the confirmation engine or the store sync is broken.

Staff need two things:
1. **A System Lab** in the admin area. It sends realistic, correctly signed webhooks through the **real** public intake, follows them through the pipeline (stored → processed → conversation / order / confirmation), and can load the system at a chosen rate to measure intake and drain. No real provider, store or Meta app is involved.
2. **A public status page,** like githubstatus.com: per-component status, uptime history, incidents and planned maintenance. It must keep working when the Trik server is down.

## Decision

### 1. Lab workspaces: real code paths, fenced data

- **Flagged and contained:** a lab workspace is an ordinary workspace with `workspaces.sandbox = true`. Staff create one from the Lab; it sits in a **"Trik Lab" organization**, and the staff member is its owner. They can open it in the seller app and watch the inbox, the board and orders fill up.
- **Fenced off:** lab workspaces are excluded from every metric, the overview, pilot results, billing and the status page's numbers. Deleting one removes all its data (normal cascade).
- **Lab numbers** use a new WhatsApp provider, **`lab`**:
  - like the existing `fake` provider: no external calls; sends return `wamid.lab.*` ids;
  - webhooks are signed with the per-number shared secret (`X-Trik-Webhook-Secret`), exactly like 360dialog;
  - **allowed in production only for numbers of a sandbox workspace** (checked on connect and on every webhook and send).
  - Real numbers can't use it, and lab numbers can't use real providers.
- **Lab stores** (Shopify and EasyOrders) are rows in the sandbox workspace with made-up shop domains (`lab-<id>.myshopify.com`). They are **fenced from the outside world:**
  - **No write-back:** confirmations, cancellations and notes are recorded, never sent to Shopify or EasyOrders.
  - **EasyOrders' order fetch** (`EasyOrdersClient::order`) is answered from the order the Lab sent (kept in cache), never the real API.
  - **Shopify signatures:** a separate `commerce.shopify.lab_secret` (generated per server, in the vault). It is accepted **only** for shops whose store is in a sandbox workspace, so it can never sign a webhook for a real store.
  - **Shopify topics that call Shopify back** (`fulfillments/*`) are not offered for lab stores.
- **The fence is enforced at the sending side and tested:** every client that would call Shopify, EasyOrders or a BSP refuses a sandbox store or number. That holds even if a setting is wrong.

### 2. Scenarios

Each scenario is a named recipe that builds real payloads (from the same fixtures the tests use) and signs them like the real sender.

| Source | Scenarios |
|---|---|
| WhatsApp (Cloud API envelope: 360dialog, Meta Cloud, BEON-style BSPs) | inbound text (Arabic and English), image, location, voice note, quick-reply button, reaction; statuses sent, delivered, read and failed (with Meta error codes and pricing) |
| Shopify | orders/create (COD, Egyptian address), orders/updated, orders/cancelled, app/uninstalled, customers/data_request, customers/redact |
| EasyOrders | order created, order-status-update |
| **Journeys** | **"COD order confirmed":** a Shopify order → the confirmation template goes out (lab send) → `delivered` and `read` → the customer taps **Confirm** → the order is confirmed (and the write-back is recorded, not sent). **"Customer changes the address":** the same journey, but the customer taps **Change** → escalated to the board. **"No answer":** reminders, then escalation |

**Provider formats:**
- **Meta Cloud and 360dialog** share the Cloud API envelope.
- **BEON or any other BSP** gets a format preset once its documentation is available. Until then it's treated as Cloud API-compatible, the common case for BSPs.
- **Meta's own route** (`/webhooks/whatsapp/meta_cloud`, app-secret HMAC) is checked only when a Meta app secret exists. The Lab never invents one.

### 3. Runs: single, journey, load

A run is recorded (`lab_runs`: who, scenario, parameters, status, counters, timings), and every run is in the platform audit log.

- **Single:** send one webhook and show the response (status, body, latency). Then a **trace** that follows it through: delivery stored → processed → message or order created → conversation and badge updated → the real-time event published. Each step is timed, from the database and the event log.
- **Journey:** the steps above in order, waiting for each effect before the next, with a pass/fail per step. This is the **"check the full system" button**: one click runs the main journeys and gives a green or red report.
- **Load:**
  - **Settings:** a rate (deliveries/second), a duration and a mix (e.g. 25% inbound text, 75% statuses), sent by queue workers from the server.
  - **Measured:** accepted, rejected, intake latency (p50/p95/p99), the backlog over time, and **drain throughput** (deliveries processed per second until the backlog is empty). This is the number CLAUDE.md quotes as ~3,000/s per worker.
  - **Target:**
    - **internal** (`http://api:8080`, the default for load, so Cloudflare's rate limiting and WAF aren't the bottleneck);
    - **public** (`https://api.trik.chat`, through Cloudflare and the edge, the default for single and journey runs).
  - **Guard rails:**
    - capped at 500/s and 5 minutes per run, and one load run at a time;
    - needs `platform.maintenance.manage` and step-up;
    - an **automatic stop** if the API's error rate or the real (non-lab) webhook backlog crosses a threshold. Real sellers always come first.
  - **For bigger tests,** the k6 script stays: it runs against staging, or from outside the server.

### 4. System check (health)

The Lab sits next to the System health screen (ADR 0013 §8):
- **Component checks:** database and the `trik_app` role, Redis, queues (depth, oldest job), scheduler heartbeat, Centrifugo, mail transport, backups (#352), disk.
- **The latest "full check" journey result,** and a history of runs.

The same component checks feed the status page.

### 5. The public status page (status.trikhq.cloud)

**It runs outside the Trik server:**
- a **Cloudflare Worker** on `status.trikhq.cloud`, with its state in **D1**;
- if the server is down, the page still loads, and it says the server is down.

**What it checks:**
- **Every minute** (a Cron Trigger), the Worker probes from Cloudflare's network:
  - `https://trik.chat`;
  - `https://app.trik.chat`;
  - `https://api.trik.chat/readyz`;
  - `GET https://api.trik.chat/v1/status`. This is a public, cached JSON: per-component state computed on the server from the health checks (webhook intake backlog, message delivery failure rate, store sync lag, queue lag), **lab workspaces excluded**, plus active incidents and planned maintenance.
- **When a probe fails,** that component shows as down even if the server can't report it.

**What it stores:** per component and minute, operational / degraded / outage. That gives **90-day uptime bars** and percentages per component, as on githubstatus.com.

**Components shown:**
- Website (trik.chat);
- Web app;
- API;
- WhatsApp messages: receiving;
- WhatsApp messages: sending;
- Store sync (Shopify, EasyOrders);
- Real-time updates;
- Email.

**Incidents and maintenance:**
- Written in the admin area (`platform.maintenance.manage`): title, affected components, impact, and timeline updates (investigating → identified → monitoring → resolved), in Arabic and English.
- Stored in the database and served through `/v1/status`. The Worker keeps the last copy, so incidents still show during an outage.
- **Later:** subscribe by email or RSS.

**The page:** server-rendered by the Worker (no client framework), Arabic and English, the Trik brand, cacheable for 30 seconds. It never shows internal details (no error messages or hostnames), only states and staff-written text.

**Deploying:** `services/status-worker` (TypeScript, Wrangler), deployed by a GitHub Action with a Cloudflare API token scoped to Workers on the trik.chat zone. DNS `status` is a Worker route.

**Amended 2026-11-29** (plan 3 in `docs/plan/hq`):
- **Where it lives:** `status.trikhq.cloud`, the only public name on trikhq.cloud. A second Cloudflare Access application on it, with a Bypass policy, lets everyone in; `trikhq.cloud` and `*.trikhq.cloud` stay staff-only.
- **The page:** a Vue 3 SPA served by the Worker.
- **History:** kept in D1 instead of KV.
- **Staff sign-in:** with passkeys or hardware keys, because the domain is now public.

## Phases

| Phase | Scope |
|---|---|
| **L1 · Lab foundations** | `workspaces.sandbox`, the Trik Lab organization, the `lab` provider (fenced), lab stores with the outbound fence, `lab_runs`, single-webhook scenarios with the trace, admin screen |
| **L2 · Journeys and the full check** | The confirmation journeys, pass/fail per step, the "check the full system" button, run history |
| **L3 · Load** | Load runs from queue workers: intake and drain measurement, live chart, guard rails and auto-stop |
| **S1 · Status API and incidents** | `GET /v1/status` (component states from health checks, lab excluded), incidents and maintenance in the admin area |
| **S2 · Status page** | The Cloudflare Worker: probes, KV history, 90-day bars, incident pages, Arabic and English, deploy workflow |
| **A1 · Viewing** (ADR 0013) | Overview, accounts and diagnostics. Continues in parallel |

## Consequences

**Easier:**
- The whole product can be exercised, demonstrated and load-tested before any real integration exists.
- Every release can be checked end to end in one click.
- Customers get an honest, independent status page.

**Harder:**
- The fence (lab stores and numbers never call out) has to hold everywhere a client is used, so it has a test per client.
- Lab data in production must stay out of every number shown to sellers or used for decisions.
- A second deployable (the Worker), with its own token.

**Rejected:**
- **Running the Lab against a separate staging stack only:** that's the right place for big load tests, but checking production end to end needs production.
- **Calling handlers directly instead of HTTP:** it would skip signature checks, routing, the edge and the queue, the parts most likely to break.
- **A status page served by the Trik server:** it would go down with the server.
- **A third-party status service:** another vendor tied to the owner's identity, and less control over the components.
