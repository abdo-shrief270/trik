# A 15-minute product tour

A script for a sales demo, a buyer's technical review or your own first look at Trik, using the demo data. Run
`make demo args=--with-hq` first ([developer getting started](developers.md)) and keep the logins it prints (the
password and the HQ authenticator secret are made for each run and shown only once); everything below is already in the data, and nothing is
ever sent to a real customer (the demo workspaces run on the System Lab's fake WhatsApp provider).

**Before you start.** Open the seller app (http://localhost:3000) and HQ (http://localhost:3200) in two windows. Sign in
to the seller app as `owner@demo.trik.test` with the printed password and pick **Layla Fashion**, the Arabic-first
store, so the audience sees right-to-left screens. Keep **Nile Electronics** for the English view. HQ takes
`hq@demo.trik.test`, the same password and a code from the authenticator secret printed by `make demo`.

## Part 1. The seller app (10 minutes)

### 1. The board: "Trik does the confirming" (3 min)

Open **Confirmations**. [Guide](../guides/en/confirmation-board.md), [rules](../guides/en/confirmation-rules.md).

- The queue, in the side panel: **New**, **Awaiting customer**, **Needs a call**, **Trik'd**, **Cancelled**. "Trik sent the confirmation on
  WhatsApp and moves most orders by itself. Your team only touches the ones that need a person."
- **Needs a call** is the daily work list: no answer after the reminders, a customer who asked for a change, an unclear
  address. Point at the reason on each card.
- Open a high-risk order: the **risk score with its reasons** (a refusal before, a high value, an incomplete address).
  [Guide](../guides/en/refusal-risk.md).
- Show an order with a **low-confidence address**: Trik reads the Arabic address, scores it, and asks for what is
  missing. [Guide](../guides/en/address-capture.md).

### 2. One order, end to end (2 min)

Open an order from the list (**Orders**). [Guide](../guides/en/orders.md).

- The order card: items, totals, cash on delivery amount, courier and tracking, the customer's history.
- The **timeline**: created, confirmation sent, the customer's tap, confirmed, shipped, delivered. "Everything that
  happened, who did it, and when. It can't be edited."
- Move a pending order: confirm it, or cancel it with a reason (the reason feeds the report in step 4).

### 3. The inbox: "the same chat, with the order next to it" (2 min)

Open **Inbox**. [Guide](../guides/en/inbox.md).

- Conversations with unread counts, assignees and a **24-hour window** indicator. Open one with a customer asking about a
  size or an address change.
- The order bar sits next to the chat: the agent never leaves the conversation to look up the order.
- Reply with free text inside the window; outside it, send an **approved template** ([guide](../guides/en/message-templates.md)).
  In the demo the reply goes to the Lab provider, nothing leaves.
- Open a customer who sent **STOP**: marketing is blocked for them (consent is recorded, not a setting someone can
  forget).

### 4. Results: "what changed" (2 min)

Open **Results**. [Guide](../guides/en/results.md).

- Confirmation rate, cancellation rate, time to confirm (median and slowest 10%), confirmations by channel (WhatsApp, call,
  agent) and cancellation reasons, for the last 30 days.
- Open the **confirmation report** for the daily view. "These numbers come from the orders' own statuses, not from a
  separate tracker, so they can't drift."

### 5. Campaigns (1 min)

Open **Campaigns**. [Guide](../guides/en/campaigns.md).

- The list: a **draft** and a **completed** campaign from nine days ago. Open the completed one for its results: sent,
  delivered, read, failed.
- Open the draft: one page with the number, the approved template and the audience, a live preview, and the **count of who will receive it**, known before
  sending. The audience comes from **consent**: people who sent STOP are left out. Sending it goes to the Lab provider;
  nothing leaves.
- **Consent and import** shows how a seller records who agreed to marketing ([guide](../guides/en/campaigns.md#consent)).

## Part 2. HQ, the staff view (5 minutes)

The demo workspaces are System Lab workspaces: tick **Include lab** on the Workspaces page.
[HQ handbook](../guides/hq/en/index.md).

### 6. Overview (1 min)

Open **Overview**. [Guide](../guides/hq/en/overview.md). Alerts first, then the numbers and the two charts. "Every request
staff make here is audited: even reading."

### 7. A workspace (2 min)

Open **Workspaces** and **Layla Fashion**. [Guide](../guides/hq/en/workspaces.md).

- The organisation, its members and roles, WhatsApp number, store connection and usage.
- Staff actions that matter: suspend, change a feature or a limit. Each asks for a reason and is audited.
- Staff cannot read a seller's customers or orders without the seller granting access.

### 8. The support desk (1 min)

Open **Support desk**. [Guide](../guides/hq/en/support-desk.md). One ticket from the demo owner ("Orders from Shopify arrive twice"):
the context the seller's app attached, priority, assignment, replies and internal notes.

### 9. Health (1 min)

Open **Health**. [Guide](../guides/hq/en/health-and-alerts.md). Queues and their lag, webhook backlog,
scheduled tasks, database and Redis. Failed jobs are on **Operations**. "This is what we watch before a seller notices."

## If you have five more minutes

- Switch the app to English and open **Nile Electronics**: the same product, left-to-right, English templates.
- **Settings** › **Stores** and **WhatsApp**: connecting a store ([guide](../guides/en/connect-store.md)) and a number
  ([guide](../guides/en/connect-whatsapp.md)); the demo's are lab connections.
- **System Lab** in HQ ([guide](../guides/hq/en/system-lab.md)): run a synthetic order through the real confirmation engine.

## Resetting between demos

`make demo args=--fresh` rebuilds the demo from scratch in a few seconds and only touches demo data.
