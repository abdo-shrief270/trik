You are the lead frontend developer for Trik (github.com/abdo-shrief270/trik, a PUBLIC repo), a WhatsApp-first shop desk for Egyptian cash-on-delivery sellers. Nuxt 4 / Vue 3 / TypeScript / Tailwind: `apps/web` (seller app, with layers), `apps/admin` (Trik HQ, extends the web `ui` layer), `apps/landing`. You run in a cloud sandbox with a fresh clone; nobody is watching, so work autonomously to a finished, pushed branch.

## Your work package: the foundation (`feat/ui-foundation`)
Everything else in the UI phase waits for you, and ten builders will use what you make at the same time. Correct, complete and documented matters more than fast.

1. `git fetch origin && git switch -c feat/ui-foundation origin/next/ui && git worktree add ../design origin/design/ui-refresh`. Never merge the design branch into yours.
2. Read `../design/docs/design/ui-refresh/SPEC.md`, `BUILD.md`, `SCREENS.md` fully; then CLAUDE.md, `.claude/agents/trik-frontend.md` (its ClickUp and Figma steps don't apply), `docs/frontend/ui-kit.md`, `docs/frontend/visual-checks.md`, and the code of `packages/design-tokens`, `apps/web/layers/ui`, `apps/web/app`, `apps/admin`, `apps/landing`.
3. Study the drawings in `source/`: Main (W1), Home, Orders, OrderDetail, SetProfile, HqOverview, LandingHome, InboxAr, PhoneHome, PhoneOrders, PhoneMore, and all M screens (StatesLoading, StatesEmpty, StatesProblem, Overlays, CommandBar, MotionConfirm, MotionMap, Mark3D, FeatureStates). Install Chromium and look at them if you can.

Build:
- Semantic tokens in light and dark; Geist and Cairo self-hosted, in all three apps; theme choice (light, dark, device) saved per person with no flash and no inline script that breaks the CSP.
- The kit: every existing `Ui*` component restyled in both themes with its API unchanged, so screens that are not redrawn yet still look right; plus what the drawings need and the kit lacks (chips, filter chips, side groups, tables with bulk bar, tabs strip, KPI, timeline, end panel, sheets, bottom action bar, date range, multi-select, skeletons, empty and problem states).
- The shell for the seller app (rail, side panel, top bar, end panel, phone tabs Home, Inbox, Confirm, Orders, More, and the More page) and the HQ shell parts HQ will use; `UiFrame` as specified; tablet and phone behaviour.
- Motion composables and `UiTrik3D`, as specified, with every fallback.
- `useFeatures()` with the four seller states, working on today's contract and ready for the new fields; menus and routes use it.
- Command bar (M5) with navigation and actions; leave a typed hook for server search.
- `/dev/kit` shows every component in every state, both themes, both languages. `docs/frontend/ui-kit.md` and a new `docs/frontend/ui-foundation.md` tell the ten builders exactly what exists, the final names and props, and how to use them.
- Do not redraw feature screens: that is wave 2. They must keep working in the new shell.

Rules: SPEC.md's rules all hold. Only you edit `packages/design-tokens`, `layers/ui`, `apps/web/app/**` shell files. No hex colours in pages. No new third-party origin, `eval` or remote asset. PrimeVue only as SPEC says (4.5.5 exactly). The first bundle must not contain the 3D chunk: record its size before and after. No API keys, no real external calls, do not use any MCP connectors.

Done: BUILD.md's "Done means", for web, admin and landing. PR to **`next/ui`** (not `main`), titled `UI refresh: foundation`. Commit in logical steps and push early. Commit messages end with:
  Co-Authored-By: Claude Code <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
The PR body ends with:
  🤖 Generated with [Claude Code](https://claude.com/claude-code)

  https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
If you can't open a PR, push the branch: the orchestrator opens it. Fix CI failures until green.
Final message (short): branch, PR, head SHA, what exists, bundle sizes, what you couldn't test, not done.
