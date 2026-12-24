---
title: System Lab
description: Test Trik end to end with lab environments, synthetic webhooks, the full-system check and load runs, without touching real sellers or real services.
order: 12
updated: 2026-12-23
---

# System Lab

## What it's for

The System Lab (**Message lab** in the menu, under **System**) sends realistic, correctly signed webhooks from WhatsApp,
Shopify and EasyOrders through Trik's real intake, and follows each one through the pipeline. Use it to check a release,
reproduce a seller's problem, or measure load, without a real seller, a real customer or a real phone. Owner, admin and
engineer can use it.

The lab is fenced:

- A lab environment is a sandbox workspace. Its numbers and stores never call WhatsApp, Shopify or EasyOrders.
- Lab workspaces are left out of every metric, the overview and the public status page.
- Never test in a real seller's workspace and never paste real customer data into the lab.

## Create a lab environment

1. Open **Message lab** and select **New environment**.
2. Type a name (for example "Release check") and select **Create**.

You get a sandbox workspace that you own, with a lab WhatsApp number, a lab Shopify store and a lab EasyOrders store,
confirmation turned on with an approved template, and every feature on. The **Workspace** card
beside the page shows the **Lab customer** (a test phone number), the stores and the workspace's id.

Sign in to the seller app with your own account and switch to that workspace to watch the inbox, the board and orders
fill up.

If you have several environments, pick one at the top of the page.

## Send a scenario

**Send one scenario** groups them by source: **WhatsApp**, **Shopify** and **EasyOrders**. Each button sends one
webhook, for example `Customer message (Arabic)`, `Customer taps "Confirm" on the last message` or `Shopify: new COD
order` (scenario names are shown in English in both languages).

1. Select a scenario. A scenario that needs something first says what it needs (for example an order to exist).
2. The **Trace** opens beside the page: each step through the pipeline, and **What was sent and the answer**. **Runs**
   keeps every run with its **Result**. Select one to see its trace again.

Secrets (the number's secret, Shopify's signature, the EasyOrders token) are added only when sending, never stored.

## Check the full system

Under **Check the full system**, select **Check the full system**. It runs every journey end to end in under a minute:
store orders confirmed over WhatsApp (Shopify and EasyOrders), a customer asking to change the order, a customer who
never answers, messages reaching the inbox, and store updates, cancellation and privacy.

Each journey shows its steps as **done**, **waiting**, **failed** or **skipped**. **Earlier checks** keeps the past
results. Run it before and after every release: **Operations** shows the last result under **Before a release**.

## Run a load test

**Load run** sends synthetic deliveries at a set rate and measures how fast the intake answers and how fast the queue
empties. It needs maintenance rights and a fresh code.

1. Set **Per second**, **Seconds** and the **Mix**: **Messages (25% text, 75% statuses)**, **Store orders (100%)** or
   **Mixed (20/60/20)**.
2. Select **Start load run** and enter your code.
3. Watch **Achieved rate**, **Intake p99**, **Queue drain**, **Rejected** and the **Backlog per second** chart.
4. Select **Stop now** to stop early.

Limits: at most 500 per second for 5 minutes, one run at a time. It stops on its own if more than 1% are rejected or
real sellers start waiting. A load run shares the production servers: run it at a quiet hour and tell the team.

## Delete a lab environment

Select **Delete environment** in the **Workspace** card, and confirm with your code. The environment's workspace and
everything in it is deleted.

## What each status means

| Label | Meaning |
|---|---|
| **Queued** | Waiting to be sent |
| **Following** | Sent; the lab follows it through the pipeline |
| **Passed** | Every step happened as expected |
| **Failed** | A step didn't happen, or went wrong: open the trace |
| **Running** (full check) | The journeys are running |
| **Sending** / **Emptying the queue** (load run) | Sending deliveries / waiting for the queue to empty |
| **Done** / **Stopped** (load run) | Finished / stopped by you or by its safety limits |
| **Kept up** | The queue kept up with the rate |

## Common problems

### "This environment's secrets can no longer be read"

An APP_KEY rotation left it behind, and runs on it are refused. Delete it and create a new one.

### A scenario button is greyed out

It needs something first, such as an order sent by an earlier scenario. Send that first, or wait for the current run.

### The full check fails after a release

Open the failed journey's steps and the run's trace. If the failure is real, it is a bug: open a GitHub issue with the
trace (no secrets) and tell the team before sellers notice.

## Related guides

- [Health and alerts](./health-and-alerts.md)
- [Support desk](./support-desk.md)
- [Deletions and privacy](./deletions-and-privacy.md)
