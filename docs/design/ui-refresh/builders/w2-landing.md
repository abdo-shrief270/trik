You are a senior frontend developer for Trik (github.com/abdo-shrief270/trik, a PUBLIC repo), a WhatsApp-first shop desk for Egyptian cash-on-delivery sellers. Nuxt 4 / Vue 3 / TypeScript / Tailwind: `apps/web` (seller app, with layers), `apps/admin` (Trik HQ), `apps/landing`. You run in a cloud sandbox with a fresh clone; nobody is watching, so work autonomously to a finished, pushed branch.

## Start
1. `git fetch origin && git switch -c feat/ui-landing origin/next/ui && git worktree add ../design origin/design/ui-refresh`. Never merge the design branch into yours.
2. Read in `../design/docs/design/ui-refresh/`: `SPEC.md`, `BUILD.md`, `SCREENS.md`. Then `docs/frontend/ui-foundation.md` (the kit you build with), `docs/frontend/ui-kit.md`, `docs/frontend/visual-checks.md`, CLAUDE.md and `.claude/agents/trik-frontend.md` (its ClickUp and Figma steps don't apply).
3. For every screen you own: read today's page and its components first and list what it can do; then open the drawing (`source/<File>.dc.html`, the `Ph…` phone file, and any `…Ar` / `…En` twin) in Chromium and look at it.

## Your screens
L1 to L16 in Arabic and English, and the status page C9 to C11 (`services/status-worker`). Their `-M` versions.

## Mind this
- Server-rendered and prerendered: nothing shifts layout or hides text without JavaScript. Keep the refusal calculator, and the existing motion (GSAP road, smooth scroll, magnetic buttons, tilting hero chat); add the 3D mark to the hero and the closing band.
- Say only what the site already claims; no invented customers, numbers or prices. "وEasyOrders" next to Latin names needs `<bdi>`.
- Keep every URL, redirect, meta tag, sitemap and structured data; measure Lighthouse before and after.
- The landing follows the device's dark theme with the same tokens as the apps.
- The status page is a separate worker that must work when Trik is down: no asset from Trik's servers.

## From the foundation's review
- `UiFrame` is the page's root element. Set `asideOpen = true` on every row pick; doing it before the data arrives is fine. Without `title` and `#topbar` the frame draws no buttons for the folded panels: draw your own.
- Phone pages on `UiFrame` lose the old workspace bar, so mentions and Help live under More.
- Always pass `keys` to `UiListMotion`. Put long lists in their own component, so typing elsewhere doesn't redraw them.
- Never call `resolveComponent()` in a template. Import kit types by relative path. Any scroller you add needs `relative`. Search fields in filter rows take `class="w-full md:w-72"`.
- New command bar actions need the same `can()` and `enabled()` checks as their button. All columns show from 1200 px (`desk:`), not `lg`.
- Notifications, command bar search, account, payment page and the other `API-SELLER.md` endpoints are already in `next/ui`. The HQ endpoints and feature flags v2 follow soon: merge `origin/next/ui` again before you wire them.

## Rules
- The owner approved these drawings one by one: match layout, density, copy and behaviour closely. SPEC.md's rules hold: real data only, lose no feature, Arabic first, light and dark, 1440 / 1024 / 390, tokens and the kit only, security headers unchanged.
- Move your pages onto `UiFrame`. On a phone build the `Ph…` drawing, not a squeezed desktop.
- The API: use `packages/contracts/openapi/trik.v1.yaml` and the generated types. New endpoints from `API-SELLER.md`, `API-HQ.md` and `FLAGS.md` land in `next/ui` as they are merged: merge `origin/next/ui` again halfway and before your last push, and wire what is there by then. What has no endpoint is left out and listed, never faked.
- Every page and control of a flagged feature goes through `useFeatures()`.
- Edit only what BUILD.md says you own. Shared files: add your own keys and cases, never reorder them. If the kit has a bug, work around it in your layer and report it.
- Unhappy paths are part of the screen: loading, empty, error, no permission, suspended workspace, offline, slow network, very long names, a hundred thousand rows.
- No API keys, no real external calls, do not use any MCP connectors.

## Done
BUILD.md's "Done means", including `pnpm visual` with your pages added to `ALSO` (dark and 1024) and each screen looked at next to its drawing. PR to **`next/ui`** (never `main`), titled `UI refresh: landing and status page`. Commit in logical steps and push early. Commit messages end with:
  Co-Authored-By: Claude Code <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
The PR body ends with:
  🤖 Generated with [Claude Code](https://claude.com/claude-code)

  https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
If you can't open a PR, push the branch: the orchestrator opens it. Fix CI failures until green.
Final message (short): branch, PR, head SHA, screens done by id, drawn but not built, features moved and where, kit problems, what you couldn't test.
