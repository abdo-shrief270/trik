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
- **Navigation** shows only what the staff member's `platform.*` permissions allow, in four groups: Customers, System,
  Money, Company (`app/utils/shell.ts`: `NAV`, `navGroups()`). The API checks every request anyway.
- **Shell** (`app/layouts/default.vue`, `HqNav`, `HqAccountMenu`): from 1200 px the rail and the menu beside it; on a
  tablet the rail and a drawer; on a phone a dark top bar (menu, search, account) and the drawer. Pages have `UiFrame` as
  their root. Ctrl/⌘ K opens the command bar (workspaces, users, pages, actions). Language, theme, "Your access" and
  sign-out are in the account menu. The counts in the menu are read once when HQ opens, not on a timer: every admin
  request is a row of the audit log (`useHqCounts`).
- **Pages:** overview, workspaces (a workspace has tabs: summary, members, channels and stores with diagnostics, billing,
  features, support, audit, timeline), users, support desk, deletions; health, features, releases, operations (failed
  jobs, backups, releases, maintenance mode), status page, message lab; plans, plans and features, coupons;
  announcements, staff, audit log.
- **Feature flags** (`pages/features`, `pages/releases`, `pages/plans/features`, the workspace's Features tab): the API
  decides, the screens only say what it answered (`app/utils/features.ts`). Every screen shows the result and the rule
  behind it, a change asks the API how many workspaces it touches before it can be saved, and it needs a reason and a
  fresh code. **Picked customers have no effect while a feature is on `default`** (the server's setting): the page says so.
- **Time:** every date in HQ is Cairo time, date fields included (`app/utils/time.ts`, `useWhen()`).
- **Phone:** HQ is fully usable at 390 px and nothing scrolls sideways. Lists use `HqTable`: the kit's `UiTable` with a
  `#phone` slot (`HqRow`) for the compact rows of the drawings. `tests/unit/shell.spec.ts` keeps it that way.
- **States:** every page shows a skeleton while loading, an empty state that says what would appear there, and an
  error state with a retry (`UiTable` + `UiEmptyState` / `UiErrorState`, or a card with them). A background refresh
  that fails keeps what is on screen and adds a quiet note. The result of an action is a toast; a form's own error is
  a `UiAlert` in the form. A confirmation is `useConfirm()` (never `window.confirm`); an action that needs a reason is
  `ActionDialog` (it shows what the action touches, and asks for the fresh code in the same box).
- **Live regions:** pages never write `role="alert"` / `role="status"` / `aria-live`. Toasts, `UiErrorState` and
  `UiAlert live` own them, and `HqAnnounce` is the one local live region (Health: one stable sentence per state of
  the watch, so a 30-second poll announces nothing; a stopped watch is said once, not once per region).
- **Screenshots:** there is no e2e suite yet. `pnpm visual admin` in `apps/web` screenshots every HQ page from a
  `pnpm generate` build with the API mocked from the contract, in Arabic and English, at 1440, 1024 and 390 px, in light and dark, and fails
  on sideways scrolling, unnamed controls and unlabelled fields (`docs/frontend/visual-checks.md`). CI does not run
  it yet.

## Design system

- **Shared:** the app extends `../web/layers/ui` (components, icons, toasts) and imports the web app's stylesheet (`../web/app/assets/css/main.css`: tokens, theme), so both apps look the same. The edge image copies those two folders, and CI runs this app when they change (`.github/workflows/admin.yml`).
  The layer's files resolve `vue` from `apps/web/node_modules`, so both apps must install the same `nuxt`, `vue`,
  `vue-router` and `vue-tsc` (two copies of vue break the template types). CI checks this, runs this app when
  `apps/web`'s `package.json` or lockfile change, and Dependabot updates both apps in one PR. Bump them together.
- **Deliberately different:** the shell is a different colour, with a red **Staff** badge, so the admin area is never mistaken for a seller's.
- **Own copy:** this app has its own text (`i18n/locales/{en,ar}.json`, English by default), including the `ui.*` keys the shared components use.
- **Local components that may move to the kit:** `HqBarChart` (daily bars with a round scale, hover / arrow-key values
  and a table view), `HqNav` + the drawer in the layout, `HqDetailSkeleton`, `HqAnnounce` (a polite live region for
  one stable sentence), `HqDateTimeField` (a `datetime-local` field in the kit's frame), `HqTable` + `HqRow`, `HqChoices` (radio cards), `HqCard`, `HqFacts`. Formatting goes through the
  kit's formatters (`apps/web/layers/ui/utils/format.ts`), never `Intl.*` directly.

## Deploying

The edge image builds it (`infra/edge/Dockerfile`, stage `admin`, `ADMIN_DOMAIN=trikhq.cloud`), and Caddy serves it at `{$ADMIN_DOMAIN}` with its own Cloudflare Origin Certificate (`hq_tls`). Only `/v1/admin` and below go to the API; any other `/v1` path is 404. The CSP is same-origin only; there's no referrer, no indexing, and no caching of pages. No CORS entry is needed. First-time setup (DNS, Cloudflare Access, staff) is in `docs/runbooks/admin.md`.
