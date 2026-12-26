---
title: Automations
description: Let Trik send a message, add a tag or hand a chat to your team by itself when something happens.
order: 15.2
updated: 2026-12-26
---

# Automations

## What it's for

An automation does a follow-up for you: when an order ships, send the tracking link; when a customer asks about the
price, answer. You choose when it starts, for whom, and what it does.

Automations are there if they are on for your workspace. Until then, the menu has no **Automations**, or shows it locked. Owners,
admins and marketers create and publish them. Supervisors and read-only members can look. **Automations** is in the icon
menu on a computer, and under **More** on a phone.

<a id="recipes"></a>

## Start from a recipe

A recipe is a ready automation in Arabic and English: thank the customer after they confirm, remind them of a cart, send
a shipping update, ask for a review, answer common questions.

1. Open **Automations** and find the recipes under **Recipe library**. Before your first automation, the page opens on
   them, under **Start with a recipe**.
2. Each one says if it needs a template. A template has to be approved before you publish
   ([Message templates](./message-templates.md)).
3. Choose **Use recipe** (**Use** in the short list). It opens as a draft. Nothing runs yet.
4. Check every step, and put your own words where they matter, such as your prices or your return policy.
5. [Test it](./automations.md#test), then choose **Publish**.

## Build your own

1. Choose **New automation**, type a name and choose **Create draft**.
2. Choose the first box, **When it starts**, and set **Starts when**: a new order, a delivery, a word in a message, a
   cart left, a customer who went quiet, and more.
3. In the same panel, **For whom** adds conditions, and **Limits** stops it from writing too often, such as
   **Only once per customer**.
4. Choose the plus sign under a box to add a step: **Send a message**, **Send a WhatsApp template**, **Wait**,
   **If… then…**, **Tag**, **Assign the chat**, **Hand to a person**, **Leave a note** and others.
5. Choose a step to fill in its settings.
6. Choose **Save draft** whenever you like, and **Publish** when it is ready.

**Send a message** only works if the customer wrote in the last 24 hours. After that you need a template. Marketing
messages go only to customers who agreed, outside quiet hours. An automation holds up to 50 steps.

<a id="test"></a>

## Test before you publish

1. In the automation, choose **Test run**. It is on the **Runs and versions** tab.
2. Choose a customer, and an order if the automation needs one.
3. Choose **Run test**. Trik shows if the customer would enter, what each step would do and the estimated cost.

Nothing is sent.

## Publish, change or pause

**Publish** starts it for each new customer it fits. If something is missing, Trik lists **A few things before it can be
published**.

When you edit a live automation, the published version keeps running until you publish again. Customers already in it
finish on the version they started with.

The switch in the list, or **Pause** in the menu, stops new customers from entering. **Archive** ends it for good. When
two automations answer the same message, the higher one in the list goes first.

<a id="runs"></a>

## See what it did

The list shows how many times each automation ran and finished, its messages and its cost. For the details, open the
automation and choose **Runs and versions**:

- each run shows the customer, where it is and how it ended. Choose one to see its steps;
- **Versions** lists what you published. **Restore** publishes an older one again.

Finished runs are kept for 90 days.

| Status | What it means |
|---|---|
| **Running** | On its way through the steps. |
| **Waiting** | In a **Wait** step, or until a message may go out. |
| **Completed** | It went through every step. |
| **Exited** | It left early, for example because the customer ordered. |
| **Failed** | A step couldn't be done. The run says why. |

## Common problems

### A message was skipped: "The 24-hour window was closed"

Use **Send a WhatsApp template** instead of **Send a message**.

### "This step needs a permission you don't have."

An automation can do only what the person who publishes it may do. Ask an owner or an admin to publish it. If that
person's role changes later, someone who has the permission must publish it again.

### Someone else saved the automation while I was editing

Trik asks before it replaces anything. **Keep mine** replaces their version with yours. **Take theirs** shows their version,
and your changes on the page are lost.

## Related guides

- [Message templates and the 24-hour window](./message-templates.md)
- [Customer segments](./segments.md)
- [Campaigns and consent](./campaigns.md)
- [Quick replies](./quick-replies.md)
