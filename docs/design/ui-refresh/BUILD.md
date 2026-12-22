> **ON HOLD (2026-12-22, owner's decision).** All screens are being designed first; nothing is built until the owner approves
> the full set. If you are a builder: stop now, push nothing, open no PR, and end your session with "stopped: on hold".

# UI refresh: who builds what

Seven builders work at the same time, one branch each. Read `SPEC.md` first, then CLAUDE.md, `.claude/agents/trik-frontend.md`
(its ClickUp and Figma steps don't apply here), `docs/frontend/ui-kit.md`, `docs/frontend/visual-checks.md`, and the code you
are about to change. Work autonomously to a finished, pushed branch with an open PR; nobody is watching.

| Branch | Builds | Owns (only this builder edits it) |
|---|---|---|
| `feat/ui-base` | Tokens, kit restyle, shell, motion, `UiTrik3D`, W3 Home | `packages/design-tokens`, `apps/web/layers/ui`, `apps/web/app/**`, layer `auth`, `docs/frontend` |
| `feat/ui-inbox` | W1, W2, W11, W12 | layer `inbox` |
| `feat/ui-orders` | W4, W5, W6 | layers `confirmations`, `orders` |
| `feat/ui-reports` | W7, W8 | layers `analytics`, `campaigns` |
| `feat/ui-automations` | W9, W10 | layers `automations`, `onboarding` |
| `feat/ui-hq` | H1, H2 and the HQ shell | `apps/admin/**` |
| `feat/ui-landing` | L1 | `apps/landing/**` |

Shared by the web builders: `apps/web/i18n/locales/{ar,en}.json` (add keys inside your own area's object, never reorder the
file), `apps/web/tests/visual/{mock,pages}.mjs` (append your cases). Need something from the kit that isn't there? Build it
in your own layer and say so in the PR; don't edit `layers/ui`.

## Order

1. `feat/ui-base` starts from `main`, merges `origin/design/ui-refresh` in, and within its first commits pushes the **contract**:
   the new tokens, the rail and side panel, `UiFrame`, `UiSideGroup`, `UiChip`, and the motion composables with their final
   names and types, working in both languages. Then it adds the file `docs/design/ui-refresh/READY.md` (what exists, how to use
   it) and pushes. Everything else in its list comes after that.
2. The other builders read and plan first, then poll `git fetch origin && git cat-file -e origin/feat/ui-base:docs/design/ui-refresh/READY.md`
   every 3 minutes, for up to 90 minutes. When it exists: branch from `origin/feat/ui-base`. If it never comes, branch from
   `main`, build to the SPEC's component contract inside your own layer, and say so in the PR.
   `feat/ui-landing` doesn't wait: it shares only the tokens, so it starts from `main` with `origin/design/ui-refresh` merged in,
   and merges `origin/feat/ui-base` once it is ready, to pick up the tokens and `UiTrik3D` (it can't extend the layer: copy the
   3D scene code into landing and keep the two alike).
3. Merge `origin/feat/ui-base` (or `main` once it is merged) again before your last push. Never force-push, never push to `main`.

## Per branch

- **ui-base:** restyle every existing `Ui*` component to the SPEC without breaking its API, so screens that aren't redrawn yet
  still look right. Sign-in, sign-up and the password pages get the new look and `UiTrik3D`. Home: "Do next" is built from
  real data (board, inbox, call queue endpoints). Update `/dev/kit` and `docs/frontend/ui-kit.md`. Record the size of the first
  bundle before and after; the 3D chunk must not be in it.
- **ui-inbox:** the end panel with customer, order, risk, profit and delivery stays open from `xl`. Each block shows only with its
  permission and feature flag. Keep the composer's speed: no animation may delay typing or sending.
- **ui-orders:** the confirmation board, call queue, bulk actions, orders list, new order and the order page. Confirming an order
  is where the signature animation lives.
- **ui-reports:** the reports pages and campaigns (list, new, detail, consent). Charts stay hand-drawn SVG unless the kit has one.
- **ui-automations:** new screens on the existing `/automations` API (list, recipes, the builder as drawn, versions, test, runs,
  stats), behind its feature flag, linked from the rail only when the flag is on. First-run onboarding on the existing setup
  steps and endpoints, with `UiTrik3D`.
- **ui-hq:** the HQ shell (ink rail, staff tag, grouped side panel, phone drawer), overview and workspace page; every other HQ
  page must look right in the new shell. Staff roles still decide what shows. Tabs and actions that exist today all stay.
- **ui-landing:** as drawn, plus **keep the refusal calculator** (between the board and the problem sections) in the new look. Keep
  and restyle the existing motion (GSAP road, smooth scroll, magnetic buttons, tilting hero chat), add the 3D mark to the hero
  and the closing band. The other landing pages take the new header, footer and tokens. It is server-rendered and prerendered:
  nothing may shift layout or hide text without JavaScript. Say only what the site already claims.

## Done means

- `pnpm lint`, `pnpm typecheck`, `pnpm test` and `pnpm generate` pass for each app you touched (admin also when `layers/ui`
  changed); new logic has unit tests; `pnpm visual <app>` passes if Chromium can be installed, otherwise say so.
- No existing test, check or permission is loosened or removed. Update a test only when the approved design changes what it asserts.
- Don't edit CHANGELOG.md or docs/releases: put your entry in the PR body under "Changelog" (the orchestrator collects them).
- Commits are logical steps ending with:
  `Co-Authored-By: Claude Code <noreply@anthropic.com>` and
  `Claude-Session: https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF`
- A PR to `main` titled `UI refresh: <area>`, with: what changed per screen, "Drawn but not built: needs an API", features moved
  and where, bundle size, what you couldn't test, Changelog. It ends with
  `🤖 Generated with [Claude Code](https://claude.com/claude-code)` and then `https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF`.
- Watch CI and fix failures until it is green.
- The repository is public: no secrets, server addresses, personal data or real customer data, in code, tests or screenshots.
