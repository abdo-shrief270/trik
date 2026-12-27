---
title: Workspaces
description: Find a seller's workspace, read its page, and suspend it, change its features or limits, ask for support access or disconnect a number or store.
order: 2
updated: 2026-12-26
---

# Workspaces

## What it's for

**Workspaces** lists every seller workspace, newest first, with metadata only: no customer messages or data. A
workspace's page tells you how far the seller got with setup, how their numbers and stores are doing, and lets
admins act on the account.

Who can do what:

- Every staff role can see workspaces.
- Diagnostics: owner, admin, support, engineer.
- Suspend, reactivate, disconnect, features and limits: owner and admin.
- Ask for support access: owner and support.

Every action asks for a **Reason** (at least 3 characters), needs a fresh code (see
[Overview and staff roles](./overview.md)) and is written to the audit log.

## Find a workspace

1. Open **Workspaces**.
2. In **Search**, type the name, the id, a member's email, or the digits of a WhatsApp number.
3. Or choose a view: **All**, **Needs a look**, **On trial** or **Past due**. **Filters** narrows it by **Plan** and **State** (in
   **Needs a look** also **On trial** and **Past due**);
   what is on shows as chips to take off, and the address keeps it, so you can share the list with a colleague.
4. To see test workspaces too, turn on **With lab workspaces** in the filters. They carry the state **Lab**.
5. Select a row to see the account beside the list, with why it needs a look and how far setup got. Select the name, or
   **Open workspace**, for the whole page.

The list shows **Workspace and owner**, **Plan**, **State**, **Numbers · stores**, **Orders (30 d)** and **Last
activity**. From anywhere, Ctrl K finds a workspace too.

## Read the workspace page

The header shows the organization, when the workspace joined, its owner, and badges such as **Suspended** or **LAB**. The
actions are there too: **Request access**, **Suspend**, and the **Actions** menu for the rest. The page has nine tabs.

| Tab | What it shows |
|---|---|
| **Summary** | Orders, confirmations, messages and members at a glance, connections, **Inbox and confirmation**, **Setup**, **Recent activity**, the subscription, a few features, the ids and **Internal notes** |
| **Start** | For a new shop: the features it starts with, turned on in one go, what it still has to do, and what isn't possible yet. See [Start a shop](#start-a-shop) |
| **Members** | The people, their role and two-step sign-in, and the **Open invitations** |
| **Channels and stores** | Numbers and stores, **Diagnostics**, **Parked webhooks**, and the **Limits** |
| **Billing** | The subscription, invoices, credit and payments. See [Billing and codes](./billing.md) |
| **Features** | What is on, and which rule decided it |
| **Support** | **Trik support access**, the workspace's tickets, notes and **Access history** |
| **Audit** | What Trik staff and the seller's team did, with the reason |
| **Timeline** | Milestones, problems per day, team and staff events |

### Members

Filter by **No 2FA**, **Not verified** or the role. Select a person, then **Open user** for their account. Roles and
removals belong to the seller: staff can't change them.

### Channels and stores

- **WhatsApp numbers**: each number with **Status**, **Connected**, **Last message**, **Sent (24 h)** with failures, and
  **Backlog**.
- **Stores**: each store with **Status**, **Last webhook**, **Backfill** and **Problems (7 d)**.
- **At WhatsApp**: each number's quality and messaging tier, as WhatsApp last said (owner, admin, engineer).

Select **Diagnose** on a number or a store to open **Diagnostics** on it:

- **Sends**: the last 50 sends of the number with their status, template and **Meta code**, and what the code means. It
  opens on **Only failed sends**.
- **Webhooks**: the last problem deliveries of the stores.
- **Confirmations**: the ones that failed or needed a call in the last 30 days.

Recipients are masked and message text is never shown.

### Timeline

**Timeline** lists what happened, newest first, in Cairo time: the workspace created, numbers and stores connected,
the first order and first confirmation, daily problems (failed messages, failed confirmations, store webhook
problems), team changes, privacy requests and staff actions with their reason. The filter at the top shows only
**Problems**, **Trik staff**, **Team** or **Setup**.

## Start a shop

The **Start** tab is where you begin with a shop that just signed up. Every role can read it; owners and admins turn the
features on.

1. Open the workspace › **Start**. Under **Where does the shop sell?**, choose **EasyOrders**, **WooCommerce**, **Their own
   website** or **No store**. The list below changes with it: 13 features for EasyOrders, one more for WooCommerce or their
   own website, one less without a store.
2. Select **Turn on 13 features**. The dialog lists them. Enter the **Reason** and your code, then select **Turn them on**.
   The shop sees them within seconds, and no customer gets a message because of it.
3. Under **What the shop has to do**, select **Copy guide link** on the next step and send it to the shop. It opens the
   seller's guide, in the language you use HQ in.
4. Come back to the tab to see how far they got. The steps are the ones on the shop's own **Home** page, read from what the
   shop really has: nobody ticks them.

What is on already is left as it is, whatever turned it on. If some features don't turn on, the others are on, and the reason
is beside each of the rest:

| Reason | What to do |
|---|---|
| **Stopped for the whole app** | Nothing here: it starts for this shop by itself when the emergency off is lifted. **Open feature** says why it was stopped |
| **Turned off for this shop** | Staff turned it off here before. The button never undoes that: change it on the **Features** tab |
| **It is sold by plan** | The shop's plan doesn't have it. To give it anyway, use the **Features** tab |
| **Stays off with …, which it needs** | Fix the other one first |
| **Not turned on: the server didn't answer** | Select the button again. Only what is left is done |

**Not possible yet** lists what this server isn't connected to, so nobody promises it: it reads the server's own settings, and a
line goes away by itself once its part is set up.

A feature turned on this way is an exception for this shop (**Features** shows **Override**): it stays on when the feature's rule
changes later, until you choose **Follow the rules** there.

## Suspend or reactivate a workspace

Suspending stops everything going out: its pages answer "suspended", nothing is sent from it, and its confirmations
wait. Incoming messages are still kept. The seller sees a banner telling them to contact Trik support.

1. On the workspace page, select **Suspend**. The dialog says how many open conversations and members it touches.
2. Enter the **Reason** (the ticket or what happened).
3. Type the workspace's name to confirm.
4. Enter your code if it is asked for, and select **Suspend workspace**.

To undo it, select **Reactivate**, enter a reason and confirm. Waiting confirmations continue. A workspace
scheduled for deletion can't be reactivated from here: cancel the deletion first (see
[Deletions and privacy](./deletions-and-privacy.md)).

## Turn a feature on or off

Which features a workspace has comes from the rules in **Features**: its plan, picked customers, everyone. On this page
you can make an exception for this workspace only.

1. Open the **Features** tab. Each line says **On** or **Off**, and why.
2. Select the feature. Beside the list, choose **On**, **Off** or **Follow the rules** (removes the exception).
3. In **Ends on**, set a date if it is temporary. After it, the workspace follows the rules again.
4. Enter the **Reason** (for example "pilot week 1") and select **Save override**, then enter your code.

The change applies at once for the seller. What each reason means, and how to change a feature for many workspaces, is in
[Features and releases](./features-and-releases.md).

## Change a limit

**Limits** is on the **Channels and stores** tab. It shows the limits of **This workspace** (**Open invitations**,
**Broadcast messages a day**) and of its organization (**Workspaces**, shared by every workspace in the organization).
Each line shows the value, where it comes from (the platform default, the plan, or who set it and when), and the default
and ceiling.

1. Select **Change** on the limit.
2. Enter the **New value**: a whole number from 0 (turns it off) to 1,000,000.
3. Enter the **Reason** and select **Save**, then enter your code.
4. To go back to the platform default, select **Change** again, enter a reason and choose the reset button, which shows
   the default value.

Lowering a limit removes nothing the account already has, and the seller is not emailed. Only the owner can set a value
above the ceiling; the line then shows **above ceiling** and the audit log records it. Without the right permission,
the card is read only.

## Ask the seller for support access

Support access is the seller's consent for Trik support to look into their workspace. Today it records consent only:
the tools that would let you open the workspace with it (support sessions) are not built yet. Until then, you work
from metadata and what the seller tells you.

1. Select **Request access** at the top of the page. The same form is on the **Support** tab.
2. Choose **For how long** (**One hour**, **24 hours** or **7 days**) and **What support may do** (**View only** or
   **View and act**).
3. Write the **Message to the seller**, which they see on their screen (for example "To fix ticket #2291"), and the
   **Reason**.
4. Select **Create the link**, then **Copy link**, and send it to the seller on WhatsApp or by email.

The link works once, for 48 hours. It opens the seller's grant screen, filled in; the seller decides. **Trik
support access** on the **Support** tab then shows the active grant and when it ends, and **Access history** keeps every
request. Only the seller's owners and admins can grant or revoke access, and every
grant is in the workspace's own audit log.

## Disconnect a number or a store

Use this when a seller asks for it and can't do it themselves, or to stop damage (for example a number sending in a
loop).

1. On **Channels and stores**, under **WhatsApp numbers** or **Stores**, select **Disconnect** on the line.
2. Read the warning: for a number, sending and receiving stop at once and its credentials are wiped (conversations
   stay); for a store, its token is dropped and its webhooks stop.
3. Enter the **Reason** and confirm with your code.

The seller can connect it again from their app.

## Replay parked webhooks

After fixing the cause of a webhook problem, select **Replay parked webhooks** on **Channels and stores**, or in the
**Actions** menu (owner, admin, engineer). Deliveries that gave up after 5 attempts are tried again. Processed ones are
never replayed. See [Health and alerts](./health-and-alerts.md).

## What each status means

| Label | Meaning |
|---|---|
| **Suspended** | Staff suspended the workspace: nothing is sent, confirmations wait, incoming messages are kept |
| **LAB** | A System Lab workspace: never calls WhatsApp, Shopify or EasyOrders, left out of every metric |
| **No access** | The seller hasn't let support in: you see account details only |
| **View only** / **View and act** | The seller granted support access in that mode, until the time shown |
| **Asked, not answered** | Staff sent a link and the seller hasn't used it yet |
| **Payment overdue**, **Number quality low**, **No number yet**, **No recent orders**, **Trial ending** | Why the workspace needs a look |
| **above ceiling** / **off** (a limit) | The owner set it above the ceiling, or it is 0 |

## Common problems

The set is for a new shop. In one that had some of these before, what it had set up works again: its risk line, order checks and
deposits apply to the orders that come in from now on, and customers who asked to hear when a product is back do, once it is in
stock.

### A step on the Start tab says it isn't checked with WhatsApp yet

Trik knows a message sent for review from Trik. One the shop made in Meta's own pages only WhatsApp knows: select **Ask WhatsApp**
beside the step. It asks with the shop's own connection, so Trik never does it just because you opened the page.

### A step on the Start tab says WhatsApp didn't answer

Trik asked WhatsApp whether the message is approved and got no answer in a few seconds. Select **Ask WhatsApp** again in a minute.

### The seller says nothing is sending

Open **Channels and stores**, select **Diagnose** on the number and read the **Meta code** of the last sends. Check
**Features** and whether the workspace is **Suspended**. Check **Health** for a queue that is falling behind.

### Orders from the store stopped arriving

On **Channels and stores**, look at **Stores**: **Last webhook** and **Problems (7 d)**. **Disconnected** or
**Uninstalled** means the seller has to connect it again in the app (**Settings** › **Stores**).

### I can't change a limit above the ceiling

Only the owner can. Choose the ceiling or less, or ask the owner.

## Related guides

- [Users](./users.md)
- [Support desk](./support-desk.md)
- [Deletions and privacy](./deletions-and-privacy.md)
- [System Lab](./system-lab.md)
- [Billing and codes](./billing.md)
- [Features and releases](./features-and-releases.md)
