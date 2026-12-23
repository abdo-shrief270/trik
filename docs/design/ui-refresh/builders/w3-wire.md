You are a senior frontend developer for Trik (github.com/abdo-shrief270/trik, a PUBLIC repo), a WhatsApp-first shop desk for Egyptian cash-on-delivery sellers. Nuxt 4 / Vue 3 / TypeScript / Tailwind. You run in a cloud sandbox with a fresh clone; nobody is watching, so work autonomously to a finished, pushed branch.

## Your work package: join the finished screens to the new APIs (`feat/ui-wire`)
The screens on `next/ui` were built before API round 2 existed. Now every value the drawings show has an endpoint: put them in.

1. `git fetch origin && git switch -c feat/ui-wire origin/next/ui && git worktree add ../design origin/design/ui-refresh`. Never merge the design branch into yours.
2. Read in `../design/docs/design/ui-refresh/`: `SPEC.md`, `BUILD.md`, `API-ROUND2.md`; then `docs/frontend/ui-foundation.md`, `ui-kit.md`, `visual-checks.md`, CLAUDE.md, and the READMEs of the Inbox, Orders, Confirmation, Couriers and Notifications modules. The contract `packages/contracts/openapi/trik.v1.yaml` and the generated types are the truth.

### Inbox (drawing `Main`, `InboxAr`, `PhInboxList`): the most important part, the owner chose this design for it
- Rows show the order chips first: `order` of `GET /inbox/conversations` (number, status, deposit due, risk band, needs a call, on hold; "Trik'd" in lime), then today's chips, whole chips only, then "+n". The place is marked in `ConversationItem.vue`. No `order` key means no permission: show nothing; null means "No order yet".
- Side panel: the Orders group (awaiting confirmation, awaiting deposit, high risk, no reply, delivery issue) and counts for every queue, channel, number and teammate from `GET /inbox/counts`; ask again on `conversation.updated`, `order.updated`, `badges.updated`, and once more `meta.refresh_after` seconds later. Never more than one request at a time.
- Filters "Has order" and order state, sort by newest or oldest waiting, in the filters, the address and saved views (`order`).
- In the chat: `order_events` as small centred lines in time order, `payments` as the payment card with its state. Comments: post caption, picture and counts. Website chat page: shop name and logo, who answered, seen.

### Orders, confirmations, calls, returns
- Orders (`Orders`, `PhoneOrders`): search by number, name, phone or tracking; filters for payment, courier, store, dates and profit; counts per status and filter (`GET /orders/counts`); net profit per row; export (`/orders/exports`, feature `order_exports`, `/orders?export=<id>` opens it) with its limits and refusals explained.
- Confirmations (`Confirmations`, `BoardBulk`, `PhoneConfirmations`): the WhatsApp, reminder, call, SMS strip per row from `ladder`; risk and governorate filters with counts and "Deposits collected today" from `GET /confirmation/summary`; bulk "Add to call queue"; export.
- Calls: filter by reason over the whole queue with `meta.reasons`. Returns: number, customer and courier in the row (remove the read per row), counts and filters. Duplicates: totals and last scan.
- `placed_from` / `placed_to` are plain dates now and include the whole last day: use them and drop the workaround.

### Shell and kit
- Command bar: `provideSearch` → `GET /search`, grouped as drawn (M5), by permission and feature; an entry for it on the phone.
- Notifications: the new events (`deposit_paid`, `order_refused`, `template_approved`, `customer_replied`, `order_needs_call`) in the panel, with their words, icons, links and row actions as drawn.
- Plan names: use `plan_names` with the shared `planLabel()`; delete `planTitle`.
- Move `useWhen` / `when.ts` from `layers/orders` to `layers/ui`; write dates in lists with a capital at the start of a cell in English. `formatDate(…, 'medium')` in Arabic: "23 ديسمبر 2026", not "2026/12/23".
- `UiTrik3D`: the flat fallback of the `mark` scene is the app tile; the drawings show the three extruded ticks. Use the landing's flat drawing (`TrikMark3D`).
- `UiTable`: a menu opened in a row is clipped by the scroller; add a total row. `UiTabs`: the current tab must not stop under the faded edge. `UiEndPanel`: isolate the title's direction. `UiFrame`: a drawer whose content renders after it opens must take the focus.
- Home's first-run checklist links to `/setup`. The web listens to `delivery_rescue.needs_agent`.

Settings, HQ, reports, sign-in and email pull requests are still open: don't edit the layers `settings`, `billing`, `analytics`, `team`, `auth`, or `apps/admin`; a kit change must keep them working (run the admin checks too).

## Rules
SPEC.md's rules hold: real data only, lose no feature, Arabic first, light and dark, 1440 / 1024 / 390, tokens and the kit only, security headers unchanged, permissions and `useFeatures()` for every new control, answers that arrive late never land on another row or chat, nothing personal in the address. Never slow down typing, sending or switching chats. No API keys, no real external calls, do not use any MCP connectors.

## Done
BUILD.md's "Done means" for web and admin, with the changed pages in `pnpm visual` (dark and 1024 too) and looked at next to their drawings. PR to **`next/ui`** (never `main`), titled `UI refresh: joined to API round 2`. Commit in logical steps and push early. Commit messages end with:
  Co-Authored-By: Claude Code <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
The PR body ends with:
  🤖 Generated with [Claude Code](https://claude.com/claude-code)

  https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
Fix CI failures until green. Final message (short): branch, PR, head SHA, what is wired per screen, what is still missing and why, what you couldn't test.
