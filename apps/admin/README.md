# apps/admin

The platform admin app for Trik staff, at **trikhq.cloud** (ADR 0013, epic #414). It's a static Nuxt single-page app, like `apps/web`, **on its own domain**:
- **one Cloudflare Access application covers the whole domain**, so only listed staff emails reach it;
- **the admin API is on the same origin:** the edge proxies `trikhq.cloud/v1/admin/*` to the API, and `api.trik.chat` refuses `/v1/admin`;
- **separate from the seller app:** no domain, cookie or session is shared.

```bash
pnpm install
pnpm dev            # http://localhost:3200 (the API must allow this origin: CORS_ALLOWED_ORIGINS)
pnpm lint && pnpm typecheck && pnpm test && pnpm build
pnpm api:types      # after changing packages/contracts/openapi/trik.v1.yaml
```

## How it works

- **Sign-in:** email, password and a code from the authenticator app (`POST /v1/admin/session`). The bearer token lives in **sessionStorage**, so it's gone when the tab closes. Sessions end after 30 idle minutes or 8 hours.
- **Session end:** any 404 or 401 from `/v1/admin` means the session is over (the admin API hides itself), so the app goes back to sign-in.
- **Step-up:** a 401 `step-up-required` opens the step-up dialog for a fresh code, then retries the call once (`adminCall` in `app/composables/useAdmin.ts`).
- **Navigation** shows only what the staff member's `platform.*` permissions allow, in three groups: Support, Platform,
  Governance (`app/utils/shell.ts`: `NAV`, `navGroups()`). The API checks every request anyway.
- **Shell** (`app/layouts/default.vue`, `app/components/HqNav.vue`): from `lg` up a sticky full-height sidebar; below it
  a top bar (menu button, the section's name, the Staff tag) and the same navigation in a drawer. The drawer is a native
  `<dialog>` (`useDialog`): focus is trapped, Esc closes it, focus returns to the menu button.
- **Pages:** overview (alert summary linking to Health, numbers, two charts with a scale, per-day values and a table
  view, "Show my permissions"), desk, workspaces, users, health, operations, status page, announcements, System Lab,
  deletions, audit log, staff.
- **Phone:** overview, desk, workspaces and users (lists and detail pages) are built for 390 px: read and triage from a
  phone, nothing scrolls sideways, tables turn into cards (`UiTable stack`). Heavy actions (limits, System Lab) are
  desktop-first. The other pages get the same treatment next (WP4b); until then the audit log and operations still
  scroll sideways on a phone.
- **States:** every list shows skeleton rows while loading, an empty state that says what would appear there, and an
  error state with a retry (`UiTable` + `UiEmptyState` / `UiErrorState`). A background refresh that fails keeps the
  list and adds a quiet note. Pages never set `role="alert"` / `aria-live` themselves: toasts and the kit's error
  state own the live regions, so text that changes on a poll is never announced.
- **Screenshots:** there is no e2e suite yet. `pnpm visual admin` in `apps/web` screenshots every HQ page from a
  `pnpm generate` build with the API mocked from the contract, in Arabic and English, at 1440 and 390 px, and fails
  on sideways scrolling, unnamed controls and unlabelled fields (`docs/frontend/visual-checks.md`). CI does not run
  it yet.

## Design system

- **Shared:** the app extends `../web/layers/ui` (components, icons, toasts) and imports the web app's stylesheet (`../web/app/assets/css/main.css`: tokens, theme), so both apps look the same. The edge image copies those two folders, and CI runs this app when they change (`.github/workflows/admin.yml`).
  The layer's files resolve `vue` from `apps/web/node_modules`, so both apps must install the same `nuxt`, `vue`,
  `vue-router` and `vue-tsc` (two copies of vue break the template types). CI checks this, runs this app when
  `apps/web`'s `package.json` or lockfile change, and Dependabot updates both apps in one PR. Bump them together.
- **Deliberately different:** the shell is a different colour, with a red **Staff** badge, so the admin area is never mistaken for a seller's.
- **Own copy:** this app has its own text (`i18n/locales/{en,ar}.json`, English by default), including the `ui.*` keys the shared components use.
- **Local components that may move to the kit:** `HqBarChart` (daily bars with a scale, hover / arrow-key values and a
  table view), `HqNav` + the drawer in the layout, `HqDetailSkeleton`. Formatting goes through the kit's formatters
  (`apps/web/layers/ui/utils/format.ts`), never `Intl.*` directly.

## Deploying

The edge image builds it (`infra/edge/Dockerfile`, stage `admin`, `ADMIN_DOMAIN=trikhq.cloud`), and Caddy serves it at `{$ADMIN_DOMAIN}` with its own Cloudflare Origin Certificate (`hq_tls`). Only `/v1/admin` and below go to the API; any other `/v1` path is 404. The CSP is same-origin only; there's no referrer, no indexing, and no caching of pages. No CORS entry is needed. First-time setup (DNS, Cloudflare Access, staff) is in `docs/runbooks/admin.md`.
