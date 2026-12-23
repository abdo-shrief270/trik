# APIs the approved seller screens need (backend)

**First check each one against the contract and the code: some exist already.** Build what is missing, smallest useful version, following the module it belongs to.
List in the PR what already existed, what you built and what you left out. Row-level security, permissions and probes as always.

**Must have**
1. Notifications (W64): per-person feed (mentions, assignments, orders, system), read state, unread count, deep link targets, realtime event, and per-event preferences (S1).
2. Command bar (M5): one search over customers, orders and conversations, limited to what the person may see, indexed and fast.
3. Account (S1, S2): name, change email with confirmation of the new address, change password while signed in, sign out other devices, recovery codes left.
4. New order (W7): find the customer by phone, and a refusal risk estimate before the order exists.
5. Contacts (W10, W11): tags with filters, add a customer, create a segment from filters.
6. Campaign detail and consent (W32, W33): failure reasons by cause; workspace consent summary and recent changes.
7. Automations list (W41): 30-day runs, messages and cost for all automations in one call; order by `priority`.
8. Returns (W9): one list of open delivery rescues for the workspace.
9. Payment page (A14, C2, C3): public state of a payment link (summary, deadline, paid time, remaining on delivery) by its unguessable token only, with nothing personal
   beyond what the page shows. Card details are never typed on Trik's pages.
10. Order tracking (C1): time of each step and the shop's WhatsApp link.

**Good to have, after the above**
Undo a confirmation within a short window (only if no message or courier step has gone out); a dry run for risk settings (S15); audit log CSV (S29); payment links list (S18);
SKUs sold without a cost (S22); conversations per tag (S24); send a scheduled report now (S26); a proration quote before a plan change (S33).
