# status-worker: the public status page

`status.trikhq.cloud` (ADR 0014 §5, plan `docs/plan/hq/03-status-page.html`, #441). It is a Cloudflare Worker, so
it keeps working when Trik's server doesn't. When the server is down, the page still loads and says so.

| Piece | What it does |
|---|---|
| Cron Trigger, every minute | Probes `trik.chat`, `app.trik.chat` and `api.trik.chat/readyz` from Cloudflare's network: 2xx is up, over 3 s is degraded, a failure is retried once after 2 s before it counts. It also reads `api.trik.chat/v1/status` (#440) for the server's own component states and the published incidents. One row per component per minute goes into D1 |
| `src/shared/status.ts` | How a minute's state is decided (`combine`). See the rules below |
| D1 (`migrations/`) | `minute_state` (7 days), `daily` per Cairo day (400 days, for the 90-day bars), `snapshot` (the last `/v1/status`), `incidents` (every incident ever published, for history) |
| JSON | `/api/summary.json`, `/api/history.json`, `/api/incidents.json`, `/api/incidents/{id}.json` |
| Pages | `/` (Arabic), `/en`, `/history`, `/incidents/{id}`: a Vue 3 SPA (`src/app`, 36 kB of JS gzipped), with the current summary and the 90 days prerendered into the HTML (shown before, and without, JavaScript). `tests/prerender.test.ts` checks that the prerender and Vue draw the same markup |
| Look | The shared tokens (`packages/design-tokens`), light or dark as the device says (`src/build/deviceTheme.ts`), and Geist and Cairo from the Worker's own files. Nothing loads from Trik's servers or a third party |
| Caching | Everything is cached 30 s at the edge, by path only (query parameters are ignored) (`stale-while-revalidate` 60 s for browsers): a flood never reaches D1 or Trik's server |
| Security | `script-src 'self'` and a strict CSP, `nosniff`, HSTS, `no-referrer`. Incident text is plain text everywhere: escaped in the prerender, never `v-html`. `/v1/status` is read through an allow-list (`parseServerStatus`): unknown fields, components and states are dropped. Only `GET` and `HEAD` |

**How a minute's state is decided:**
- **The website, the web app and the API:** the worse of the probe and the API's own word (its incidents and
  maintenance).
- **Everything that runs on the server** (WhatsApp receiving and sending, store sync, real time, email): what `/v1/status`
  computed. If the API probe fails, all of it is an outage. If the API answers but `/v1/status` doesn't, it is
  "degraded": we can't tell, so we don't say all is well.
- **Planned maintenance that is running** shows as maintenance. When the API is down, the last copy decides, because
  the maintenance may be the reason it's down.
- **Uptime** is the share of minutes not in outage. A bar is red from 5 outage minutes in a day, yellow for any outage
  or 15 degraded minutes, and blue for maintenance.

## Run it

```bash
pnpm install
pnpm test && pnpm typecheck
pnpm exec wrangler d1 migrations apply trik-status --local
pnpm dev                                    # http://127.0.0.1:8787
curl "http://127.0.0.1:8787/__scheduled?cron=*+*+*+*+*"   # run one check (it probes the real sites)
```

## Put it live (once)

1. **D1:** `pnpm exec wrangler d1 create trik-status` (signed in with `wrangler login`). Put the id it prints in the
   repository variable `STATUS_D1_ID`.
2. **An API token** (Cloudflare → My Profile → API Tokens → Create Custom Token), with only these permissions:
   - Account → *Workers Scripts: Edit*;
   - Account → *D1: Edit*;
   - Zone `trikhq.cloud` → *Workers Routes: Edit* and *DNS: Edit* (the custom domain creates its DNS record).

   Put it in the GitHub environment `status` as the secret `CLOUDFLARE_API_TOKEN`, with `CLOUDFLARE_ACCOUNT_ID`.
   Rotate it every 90 days.
3. **DNS:** delete the existing `status` record in the trikhq.cloud zone. The Worker's custom domain creates its own.
   Keep the Cloudflare Access application with the Bypass policy on `status.trikhq.cloud`.
4. Set the repository variable `STATUS_WORKER_ENABLED=true`, then run **Actions → Status page → Run workflow** (or
   push to `main`). It applies the D1 migrations, deploys, and checks that the page answers.

## Not yet (later phases)

- **S3:** a second vantage point (KVM 1, HMAC-signed), with an outage only when both agree; alerting staff.
- **S4:** email subscriptions, Atom and JSON feeds.
- **S5:** draft incidents from long outages.
