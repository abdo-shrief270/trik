# apps/web — Trik seller web app

Nuxt 4.7, Vue 3.5, TypeScript 5.9, Tailwind CSS. Arabic (RTL) and English from day one.

## Run it

```bash
pnpm install
pnpm dev                   # http://localhost:3000 (the API on :8080; see apps/api)
pnpm lint && pnpm typecheck && pnpm test
pnpm generate && E2E_BUILD=1 pnpm test:e2e   # the browser tests, as in CI (docs/frontend/browser-tests.md)
pnpm api:types             # after any change to packages/contracts/openapi/trik.v1.yaml (CI checks it)
```

A single-page app (`ssr: false`): it signs in with the Sanctum **session cookie**. On writes it fetches the
XSRF cookie once (`/sanctum/csrf-cookie`) and sends it back. Locally `localhost:3000` must be in the API's
`SANCTUM_STATEFUL_DOMAINS` and `CORS_ALLOWED_ORIGINS`; in production the app is `app.trik.chat` with
`SESSION_DOMAIN=.trik.chat`. URLs have no language prefix (emails link to `/reset-password` and `/verified`);
the language lives in the `trik_locale` cookie.

## Talking to the API

```ts
const api = useApi()                                             // typed from the OpenAPI contract
const me = await call(api.GET('/auth/me'))                       // data, or throws ApiError
const orders = await call(api.GET('/orders', { params: { ...inWorkspace(), query: { status: 'new' } } }))
```

- `call()` turns every failure (problem+json, network, a proxy's HTML) into one `ApiError` with `status`,
  `code` and per-field `errors`. Show `t(problemMessageKey(e.problem))`: the API's English text is never shown
  to Arabic users.
- A 401 while signed in resets the session and opens sign-in with `?next=` (checked by `safeNext`).
- Writes get an `Idempotency-Key`; workspace endpoints take `inWorkspace()` (the header is required by the
  contract).
- Pages are signed-in only unless they say `definePageMeta({ auth: 'guest' | 'public' })`.

## What's here

Every screen sits in the same shell (`app/layouts/default.vue`): a slim icon rail, a side panel with the page's views and
filters, the page, and an end panel for the picked row. On a phone: the tabs Home, Inbox, Confirm, Orders and More, and
panels that open as sheets. Ctrl+K / Cmd+K opens the command bar. Light and dark, Arabic and English.

| Area | Layer | Pages |
|---|---|---|
| Home, support, help, customer pages | `app/pages` | `/`, `/support`, `/help`, `/more`, `/pay/<token>`, `/track/<token>` (the last two never load a seller's session) |
| Sign-in | `auth` | `/sign-in`, `/sign-up`, `/forgot-password`, `/reset-password`, `/verified`, `/invite/<token>` |
| Guided setup | `onboarding` | `/setup`, `/settings/whatsapp-problems` |
| Inbox | `inbox` | `/inbox`, `/inbox/comments`, `/contacts/duplicates`, `/notifications`, quick replies, tags, `/widget/<key>` |
| Confirmation | `confirmations` | `/confirmations`, `/confirmations/calls`, `/confirmations/settings` |
| Orders | `orders` | `/orders`, one order, `/orders/new`, `/orders/returns`, `/orders/labels` |
| Customers | `contacts`, `crm` | `/contacts`, one customer, `/contacts/import`, segments, deals, tasks, customer fields |
| Products | `products` | `/products` |
| Growth | `campaigns`, `automations` | `/campaigns` (new, one, consent), `/automations` (builder, runs) |
| Reports | `analytics`, `team` | `/reports` and one page per report, `/results`, the live team view, quality |
| Settings | `settings`, `billing` | `/settings/…`, one `SettingsFrame` per section |
| The kit | `ui` | `Ui*` components, tokens, formatters; shared with Trik HQ |

**Features.** `useFeatures()` (from `GET /workspace/features`) decides what shows: on, locked in a bigger plan, coming soon or
hidden. Most areas above are off in production until Trik turns them on (`docs/runbooks/feature-rollout.md`).

**Live updates** (`useRealtime`, `plugins/realtime.client.ts`): one Centrifugo connection per tab for the current workspace,
with a token from `POST /realtime/token`. Badges, lists, the open chat and the board refetch on its events (`onRealtime`) and
poll only while it is down.

## Layout

The app is split into **Nuxt layers**, one per product area, so each area owns its pages, components and stores.

```
apps/web/
├── app/                   # Shell: app.vue, layouts, global middleware, home, support, customer pages
├── layers/                # One folder per area (the table above)
├── i18n/locales/          # ar.json, en.json
├── public/
└── tests/                 # Vitest unit tests, Playwright end-to-end tests, visual checks (pnpm visual)
```

## Rules

- Before a PR that touches a screen: `pnpm visual` (screenshots of web, admin and landing in Arabic and English at
  1440, 1024 and 390 px, light and dark; fails on sideways scrolling, unnamed controls and unlabelled fields). See
  `docs/frontend/visual-checks.md`. CI does not run it yet.
- Colours, fonts and spacing come only from `packages/design-tokens`. No hard-coded hex values.
- Every string goes through i18n. Use logical CSS properties (`margin-inline-start`) so RTL works without extra code.
- Server state through a typed API client generated from `packages/contracts/openapi`.
- Real-time updates through Centrifugo channels; polling only while it is down.

The design system (tokens, formatters, every `Ui*` component, the RTL and Western-digit rules) is documented in
`docs/frontend/ui-kit.md`; `/dev/kit` in `pnpm dev` shows all of it live.
