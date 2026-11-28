# apps/admin

The platform admin app for Trik staff, at **admin.trik.chat** (ADR 0013, epic #414). It's a static Nuxt single-page app, like `apps/web`, on its own host:
- **behind Cloudflare Access:** only listed staff emails reach it;
- **separate from the seller app:** no cookie or session is shared.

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
- **Navigation** shows only what the staff member's `platform.*` permissions allow. The API checks every request anyway.
- **Pages (phase A0):** overview (your role and permissions), audit log, staff. Viewing, control, support and maintenance screens come in the next phases (#419–#434).

## Design system

- **Shared:** the app extends `../web/layers/ui` (components, icons, toasts) and imports the web app's stylesheet (`../web/app/assets/css/main.css`: tokens, theme), so both apps look the same. The edge image copies those two folders, and CI runs this app when they change (`.github/workflows/admin.yml`).
- **Deliberately different:** the shell is a different colour, with a red **Staff** badge, so the admin area is never mistaken for a seller's.
- **Own copy:** this app has its own text (`i18n/locales/{en,ar}.json`, English by default), including the `ui.*` keys the shared components use.

## Deploying

The edge image builds it (`infra/edge/Dockerfile`, stage `admin`), and Caddy serves it at `{$ADMIN_DOMAIN}`. The CSP allows calls only to the API; there's no referrer, no indexing, and no caching of pages. First-time setup (DNS, Cloudflare Access, staff) is in `docs/runbooks/admin.md`.
