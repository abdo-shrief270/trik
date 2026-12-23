# UI refresh: who builds what

The whole UI is one phase on one integration branch, **`next/ui`**. Every UI pull request targets `next/ui`, not `main`. It goes into
`main` once, when all of it is built and checked. The orchestrator merges, and keeps `next/ui` up to date with `main`.

## Wave 1

| Branch | Base | Builds |
|---|---|---|
| `feat/ui-foundation` | `next/ui` | tokens (light and dark), fonts, the kit, shell, `UiFrame`, phone tabs, motion, 3D, states (M1 to M8), X1, `useFeatures()` |
| `feat/feature-flags-v2` | `main` | backend: `FLAGS.md` |
| `feat/ui-api-seller` | `main` | backend: `API-SELLER.md` |
| `feat/ui-api-hq` | `main` | backend: `API-HQ.md` |

## Wave 2 (starts when the foundation is merged into `next/ui`)

| Branch | Screens | Owns (only this builder edits it) |
|---|---|---|
| `feat/ui-inbox` | W1, W16, W18, W19, W62 to W64, X2, X3, X5, A15 | layer `inbox` |
| `feat/ui-orders` | W2 to W9, C6 | layers `confirmations`, `orders`, the home page |
| `feat/ui-customers` | W10 to W15, W17 | layer `contacts`, new layers `crm`, `products` |
| `feat/ui-reports` | W20 to W29, W34, W35 | layer `analytics`, new layer `team` |
| `feat/ui-growth` | W30 to W33, W40 to W42, W50 to W53, W60, W61, M9 | layers `campaigns`, `automations`, `onboarding` |
| `feat/ui-settings` | S1 to S33, W65, X4 | layers `settings`, `billing` |
| `feat/ui-access` | A1 to A7, A9 to A14, A16, C1 to C5, C7, C8 | layer `auth`, support and public pages |
| `feat/ui-hq` | H1 to H29, A8, X6 | `apps/admin/**` |
| `feat/ui-landing` | L1 to L16, C9 to C11 | `apps/landing/**`, the status page |
| `feat/ui-emails` | E1 to E16 | email templates in `apps/api` |

Each id includes its phone (`-M`), Arabic and English variants. Shared by the web builders: `i18n/locales/{ar,en}.json` (add keys
inside your own area's object, never reorder the file) and `tests/visual/{mock,pages}.mjs` (append your cases). Need something from the kit
that isn't there? Build it in your own layer and say so in the PR; don't edit `layers/ui`.

## Done means

- `pnpm lint`, `pnpm typecheck`, `pnpm test` and `pnpm generate` pass for each app you touched (admin also when `layers/ui` changed);
  new logic has unit tests; `pnpm visual <app>` passes if Chromium can be installed, otherwise say so.
- Every screen was looked at in light and dark, Arabic and English, at 1440, 1024 and 390 px, next to its drawing.
- No existing test, check or permission is loosened or removed. Update a test only when the approved design changes what it asserts.
- Don't edit CHANGELOG.md or docs/releases: put your entry in the PR body under "Changelog".
- Never force-push, never push to `main` or `next/ui`. Merge the base branch into yours before the last push.
- PR title `UI refresh: <area>`, with: what changed per screen id, "Drawn but not built: needs an API", features moved and where, bundle size,
  what you couldn't test, Changelog.
- Watch CI and fix failures until it is green.
- The repository is public: no secrets, server addresses, personal data or real customer data, in code, tests or screenshots.
