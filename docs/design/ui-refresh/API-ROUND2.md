# API round 2: what the built screens still miss (backend)

The screens of `next/ui` are built on the real contract. These are the values and actions the approved drawings show and the API doesn't give yet.
**First check each one against the contract and the code.** Build the smallest useful version in the module it belongs to; list in the PR what existed, what you built, what you left out.
Everything additive: today's clients must keep working. Read the drawing named in brackets before you design an answer.

## 1. Inbox (Main, W1): the most important part
- Conversation list rows: the customer's most relevant open order (number, display status, needs-deposit, risk score and band), in the list's own query, with no query per row. Permissions and features decide per field (no orders permission: no order block).
- Filters: has an order, order state (awaiting confirmation, awaiting deposit, high risk, no reply, delivery issue), sort (newest, oldest waiting). Counts for every queue, channel, teammate and order group of the side panel in one cached call, updated by the existing realtime events.
- Order events inside the conversation (size changed, deposit asked, link paid, confirmed), from what Trik already records, and a payment link's state.
- Website chat: the shop's name and logo for the widget, seen, who answered (first name only).
- Comments (W16): totals of open comments; post caption and picture where Meta's stored payload already has them.

## 2. Orders, confirmations, calls, returns (W3 to W6, W9)
- Orders list: filters by payment, courier, store, date and profit sign; search by order number, name, phone and tracking; counts per status; net profit per row (needs `profit` and its permission).
- Confirmations: filters and counts by risk band and city; the reminder ladder's state per order; bulk "add to call queue"; deposits collected today. Calls: filter by reason over the whole queue, with counts.
- `GET /returns`: order number and customer in each row, counts per status, filters by kind, reason and courier. Rescues: the courier's name.
- CSV export of the orders list and the confirmation board, with the export rules the other exports use (limits, formula escaping, audit, permission).
- Undo a confirmation: within 60 seconds, only while nothing has left (no message, no courier step, no billing count left wrong). If that can't be guaranteed, leave it out and say why.

## 3. Smaller
- `plan_names` (`ar`, `en`) next to `plan` in the items of `GET /workspace/features`.
- "Duplicates" (W63): totals per tab and the last scan time.
- Notifications (W64): events for a deposit paid, an order refused, a template approved, an order that needs a call, a customer's reply to an assigned chat.
- Status incident (C11): an optional "what is safe" text in both languages.

## Must hold
List endpoints stay within today's time at 100,000 orders and 50,000 conversations: show query plans, add indexes concurrently. Row-level security, explicit workspace in raw SQL, keyset
pagination with a tie-break by id, probes for every new endpoint and filter, erasure and export for anything new that holds personal data.
