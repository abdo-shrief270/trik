You are a senior frontend developer for Trik (github.com/abdo-shrief270/trik, a PUBLIC repo), a WhatsApp-first shop desk for Egyptian cash-on-delivery sellers. Nuxt 4 / Vue 3 / TypeScript / Tailwind. You run in a cloud sandbox with a fresh clone; nobody is watching, so work autonomously to a finished, pushed branch.

## Your work package: the last wiring before the release (`feat/ui-wire2`, from `origin/next/ui`, PR to `next/ui`)
Read CLAUDE.md, `docs/frontend/ui-foundation.md`, `ui-kit.md`, `visual-checks.md`, and from `origin/design/ui-refresh` (second worktree, never merged): `SPEC.md`, `API-ROUND3.md`. The contract and the generated types are the truth. A tester works on small bug fixes for the same screens on another branch: keep your commits small and to the list, don't reformat files.

### Seller app
| Where | What |
|---|---|
| Automations | Read `revision`, send `expected_revision` on save, publish and restore; 409 `automation-changed` shows whose version is newer and lets the person keep theirs or take the other |
| Assigning a chat (inbox, live view) | Send `expected_user_id` (null = nobody); 409 `assignee-changed`: say who has it now |
| Courier labels | One `GET /orders/by-ids` instead of a read per order; name the `meta.missing` ones |
| After a checkout | The return address is `/settings/billing?payment=<id>`: ask `GET /billing/payments/{payment}` until it is decided, never believe `?paid=1` |
| Shipping settings | `tracking_link`: the courier's page or Trik's |
| Automation texts | The variable `{{order.tracking_page}}` in the picker |
| Tracking page | "To pay the courier" from `remaining_on_delivery` |
| Courier report | `meta.timezone` and `currency`, and the amounts in `other_currencies` shown apart |
| Campaigns report | Pages by `cursor` |
| Inbox saved views | Keep the `sort`; drop the message that says it isn't kept |
| Confirmation board and its export | Plain dates (`placed_from`, `placed_to`) now include the whole last day: use them like the orders list |
| Custom roles | An empty description is sent as `null` |
| Customer export | 403 `export-not-visible` explained |
| Confirmation, courier, selling settings | 422 `template-language-not-approved` at its field; a wrong reminder or address template must not block saving other changes; say it on the page when the confirmation template is approved in no language any more |
| Money | `formatMoney()` and `parseMinorUnits()` (layers/ui) know how many decimals a currency has (KWD, BHD, OMR, JOD have three); every place that divides by 100 on its own uses them. The customer pages already have a right version: one shared helper |
| Shop time | Nothing in the web assumes a day starts at 00:00 or has 24 hours (Cairo's summer time starts at midnight) |

### Trik HQ
| Where | What |
|---|---|
| Features | Read `version`, send `expected_version` on change, pause, resume, roll back, lift, reschedule and cancel (never on emergency off); 409 `feature-changed` shows the current state and asks again |
| Plans and features | `expected_versions` per feature |
| Credit and trial dialogs | One `Idempotency-Key` per confirmed dialog, the same on a retry |

## Rules
SPEC.md's rules hold: lose no feature, Arabic first, light and dark, 1440 / 1024 / 390, the kit only, security headers unchanged, answers that arrive late never land on another row, nothing personal in the address. No API keys, no real external calls, do not use any MCP connectors.

## Done
BUILD.md's "Done means" for web and admin; the changed pages in `pnpm visual`. PR titled `UI refresh: last wiring`. Commit messages end with:
  Co-Authored-By: Claude Code <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
The PR body ends with:
  🤖 Generated with [Claude Code](https://claude.com/claude-code)

  https://claude.ai/code/session_01M5oMFuxFzB2ESDutJkZarF
Never push to main or next/ui, never force-push. Fix CI failures until green. Final message (short): branch, PR, head SHA, each row above done or why not, what you couldn't test.
