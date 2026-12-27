---
title: Campaigns and consent
description: Send one approved WhatsApp template to every customer who may receive it, and keep the record of who agreed.
order: 15
updated: 2026-12-24
---

# Campaigns and consent

## What it's for

A **campaign** sends one approved WhatsApp template to many customers at once: an offer, a product back in stock, a
delivery update. You choose the template, Trik works out who may receive it, and you send it now or schedule it.

Owners, admins and marketers create and send campaigns. Supervisors and read-only members can see them and their
results. **Campaigns** is in the icon menu on a computer; on a phone, choose **More**, then **Campaigns**.

Campaigns are opened store by store. Until your workspace has it, the menu has no **Campaigns** entry, or it shows it
locked or as coming soon, and the page says why.

Before your first campaign you need:

- a connected WhatsApp number ([Connect your WhatsApp number](./connect-whatsapp.md));
- an approved **Marketing** or **Utility** template ([Message templates](./message-templates.md));
- for marketing, customers who agreed to receive it (see below).

<a id="consent"></a>
## Who gets which kind of message

| Template type | Who receives it |
|---|---|
| **Marketing** | Only customers who opted in, and you recorded their agreement. |
| **Utility** | Your existing customers, unless they opted out. |

A customer who writes STOP (or "إيقاف") is opted out of every campaign at once, marketing and utility. Messages
about their own orders (the order confirmation, the address request, delivery updates) still reach them: they are
not campaigns. The list of customers is fixed when the
campaign starts: anyone who opts out before then is left out.

## Import customers who agreed

Consent has its own page, **Messaging consent**. It shows how many customers **Opted in**, **Opted out** or are
**Not recorded**, the latest changes, and the form to import numbers.

1. Open **Campaigns**, then **Consent and import** in the side panel (on a phone, choose
   **Import customers who agreed** in a new campaign's **Audience** step).
2. Choose **Choose a file**: a CSV or .txt file with one phone number per row, up to 1 MB and 50,000 rows. Trik reads
   the first column, or the column named phone, mobile or whatsapp.
3. Under **They agreed to**, keep **Marketing messages**.
4. Tick **I have proof these customers agreed to receive marketing messages**. Keep that proof (a signup form, a tick
   box at checkout, a chat): WhatsApp or a customer may ask for it.
5. Choose **Import**.

**Import finished** then shows what happened: **Newly opted in**, **Already opted in**, **Opted out, left out**,
**Repeated in the file** and **Rows we couldn't use**, with the row numbers. Customers who opted out are never opted
in again by an import. Uploading the same file twice changes nothing.

## Record one customer's consent

1. Open the customer's profile in **Customers**, or their conversation in **Inbox** and the customer's panel.
2. Under **Messaging consent**, choose **Record opt-in**, tick the confirmation and choose **Record opt-in** again.
3. To stop campaigns for this customer, choose **Opt out**.

**Show history** lists every change, how it was recorded (by the team, from an import, or by the customer writing STOP)
and when. Agents and supervisors can see consent; owners, admins and marketers change it.

## Create and send a campaign

1. Open **Campaigns** and choose **New campaign**. On a computer everything is on one page, with the **Preview** and the
   list **Before it goes** beside it. On a phone the same parts are four steps.
2. **Message**: give the campaign a name (only your team sees it), choose the number in **Send from**, choose the
   template and fill in its values. Every customer gets the same values.
3. **Audience**: send to everyone who may receive it, or to one of your [segments](./segments.md) if you have them.
   Check **Customers who can receive it now**; **Count again** counts again.
4. **When to send**: choose **Send now**, or **Schedule** with a day and time within the next 30 days. This part also
   shows the **Daily sending limit** and how long **Sending takes**.
5. **Estimated cost** shows what Meta will charge you, when your workspace has reports (see
   [What a campaign will cost](./costs-and-budget.md#campaign-estimate)).
6. Choose **Send now** or **Schedule campaign** at the end. Trik asks you to confirm the count and the cost before
   anything is sent.

The draft saves itself while you work. You can come back to it from **Campaigns** and choose **Continue editing**.

Marketing never goes out during quiet hours (22:00 to 09:00 by default, in your store's time zone). A start inside
those hours moves to when they end.

## The daily sending limit and campaigns in parts

Each workspace can send a set number of campaign messages a day: 10,000 on Starter, 50,000 on Growth and 250,000 on
Pro (50,000 without a plan). The Trik team can set a different limit for your account; WhatsApp's own limit for your
number can also be lower. **When to send** shows the limit, how much is left today, where the limit comes from and
when it starts again (midnight in your store's time zone).

A campaign bigger than what is left today still goes out: Trik sends what fits today and the rest on the next days,
in parts. **When to send** says how many parts and when the last one goes. Each later part starts when the new day's
limit starts (after quiet hours for marketing) and checks consent again: a customer who opted out in between gets
nothing more.

On the campaign's page you see "Part 1 of 2: the rest sends" with the day, and how many customers are waiting.
**Cancel remaining parts** stops the parts that haven't gone yet; what was already sent stays sent. If today's limit
was already used up, a campaign you send now is scheduled for when the limit starts again.

## Follow and cancel a campaign

Open the campaign from **Campaigns** (the side panel filters the list by status). **How far the messages got** shows
**Sent**, **Delivered** and **Read** out of every customer in the campaign, and the numbers update by themselves.
**Failed to send** gives the reasons, how many customers each one stopped, and what to do. **It may have arrived, so it
wasn't sent again** means WhatsApp didn't say whether it took the message: Trik never risks sending it twice. When WhatsApp
reports later that it did arrive, it moves to **Delivered** by itself. Where your workspace has
reports, **Replied** shows too, and **Results and cost** opens the orders and the cost of the campaign.

**Cancel campaign** stops a draft, a scheduled campaign or one that is sending. Messages still waiting are not sent;
messages already sent stay sent.

## What each status means

| Label | What it means |
|---|---|
| **Draft** | Saved, nothing sent. |
| **Scheduled** | It starts at the time shown. **Moved past quiet hours** means the start was moved to the end of quiet hours. |
| **Sending** | Messages are going out. A campaign in parts stays **Sending** between parts ("Part 1 of 2"). |
| **Sent** | Every message was handed to WhatsApp. Delivered and read counts can still rise for a while. |
| **Cancelled** | You stopped it. |
| **Didn't start** | Something stopped it when it was due to start. The page says what. |
| **Opted in** / **Opted out** / **Not recorded** | The customer's consent for marketing messages. |

## Common problems

### "Nobody can receive this campaign yet"

No customer has agreed to marketing messages, or nobody in the segment has. Import the customers who agreed, or record
it on a customer in the inbox.

### "Your daily sending limit is 0"

No campaign messages can go out from your account. Contact support to set a limit. (A campaign bigger than what is
left today is not a problem: it goes out in parts.)

### "Your budget stops this campaign"

The campaign would take you past your monthly WhatsApp budget, and your budget is set to stop marketing. Raise the
budget, or send to fewer customers (see [WhatsApp costs and budget](./costs-and-budget.md#budget)).

### "The remaining parts stopped"

A later part couldn't go out: the WhatsApp number was disconnected, the template was no longer approved, the daily limit
became 0, or your WhatsApp budget stopped it. The parts already sent stay sent. Fix that, then create a new campaign for
the rest.

### "This campaign didn't start"

The page gives the reason: the daily limit was 0, the template was no longer approved, the WhatsApp number was
disconnected, your WhatsApp budget was spent, or nobody could receive it. Fix that, then create the campaign again.

### A template is missing from the list

Only approved **Marketing** and **Utility** templates of the chosen number show. Templates marked **Not supported
yet** (for example with an image at the top) can't be sent in a campaign yet.

## Related guides

- [Message templates and the 24-hour window](./message-templates.md)
- [Segments](./segments.md)
- [WhatsApp costs and budget](./costs-and-budget.md)
- [Connect your WhatsApp number](./connect-whatsapp.md)
- [The inbox](./inbox.md)
